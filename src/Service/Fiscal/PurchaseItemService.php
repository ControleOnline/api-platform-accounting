<?php

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\InvoiceTaxItem;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderInvoiceTax;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductPeople;
use ControleOnline\Entity\ProductUnity;
use ControleOnline\Entity\Status;
use ControleOnline\Service\Inventory\InventoryCountersService;
use ControleOnline\Service\StatusService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Purchase NF-e items and their reconciliation with ERP products (api-platform-accounting#68).
 *
 * Order of the match:
 *  1. product_people (supplier + cProd) already exists: linked automatically, cost updated;
 *  2. a valid cEAN equals the barcode of exactly one product: linked automatically (#71); a barcode shared by two
 *     products is a strong suggestion, confirmed with one click;
 *  3. similar name/NCM (NCM from extra_data Fiscal/ncm): list of candidates;
 *  4. no candidate: "pending", to be linked to a product or turned into a new product.
 * Only a confirmed item feeds the cost (product_people.cost_price), and confirming writes the product_people,
 * so the next NF-e of that supplier comes reconciled. As soon as a NF-e has a confirmed item it becomes a purchase
 * order (provider = supplier, client = company, dated at the NF-e issue date) linked by order_invoice_tax, holding the
 * confirmed items at the net unit cost paid; items confirmed later are appended (#71). Items without a product stay
 * pending in invoice_tax_item (with the price paid) and no product is created without a human. A company supply or
 * expense (e.g. a toner cartridge) is marked "supply": no product, no order line, no stock, never pending again, and
 * the same supplier + cProd comes marked in the next NF-e. The NF-e is a real
 * purchase with the price paid; its order is born open (awaiting delivery, no stock) and never estimated.
 */
class PurchaseItemService
{
    public const ORDER_APP = 'PurchaseInvoice';
    private const NFE_MODEL = 55;

    public function __construct(
        private EntityManagerInterface $manager,
        private StatusService $statusService,
        private PurchaseItemParser $parser,
        private ?InventoryCountersService $counters = null,
        private ?PurchaseNoteRecorder $notes = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** A barcode of another product never stops the confirmation; this says what was left out. */
    private ?string $warning = null;

    /**
     * Creates/refreshes the items of a purchase NF-e and runs the automatic match on the ones not confirmed.
     *
     * @return array{items:int,confirmed:int,suggested:int,pending:int,supply:int,order:?int}
     */
    public function syncInvoice(InvoiceTax $invoice): array
    {
        $company = $invoice->getCompany();
        $client = $invoice->getClient();
        if (!$company instanceof People || !$client instanceof People || $client->getId() !== $company->getId()) {
            throw new \RuntimeException(sprintf('NF-e %s não é de compra da empresa.', $invoice->getInvoiceKey()));
        }
        $xml = (string) $invoice->getFile()?->getContent(true);
        if (trim($xml) === '') {
            throw new \RuntimeException(sprintf('NF-e %s sem XML.', $invoice->getInvoiceKey()));
        }

        $parsed = $this->parser->parse($xml);
        $repository = $this->manager->getRepository(InvoiceTaxItem::class);
        $report = ['items' => 0, 'confirmed' => 0, 'suggested' => 0, 'pending' => 0, 'supply' => 0, 'order' => null];
        foreach ($parsed['items'] as $data) {
            $item = $repository->findOneBy(['invoiceTax' => $invoice, 'itemNumber' => $data['itemNumber']]);
            if (!$item instanceof InvoiceTaxItem) {
                $item = (new InvoiceTaxItem())->setInvoiceTax($invoice)->setItemNumber($data['itemNumber']);
            }
            if (!$item->isConfirmed() && !$item->isSupply()) {
                $item->setCompany($company)
                    ->setSupplier($invoice->getProvider())
                    ->setSupplierCode($data['supplierCode'])
                    ->setEan($data['ean'])
                    ->setDescription($data['description'])
                    ->setNcm($data['ncm'])
                    ->setCfop($data['cfop'])
                    ->setUnit($data['unit'])
                    ->setQuantity($data['quantity'])
                    ->setUnitPrice($data['unitPrice'])
                    ->setTotal($data['total'])
                    ->setDiscount($data['discount']);
                $this->manager->persist($item);
                $this->autoMatch($item);
            }
            $report['items']++;
            $report[$item->getMatchStatus()]++;
        }
        $this->manager->flush();

        if ($report['confirmed'] > 0) {
            $report['order'] = $this->ensurePurchaseOrder($invoice)?->getId();
        }

        return $report;
    }

    /** Runs rules 1-3 on a not confirmed item. */
    public function autoMatch(InvoiceTaxItem $item): void
    {
        $companyId = (int) $item->getCompany()?->getId();
        $supplierId = (int) $item->getSupplier()?->getId();

        // 1. Supplier already linked to a product with this code.
        if ($supplierId > 0 && $item->getSupplierCode() !== '') {
            $link = $this->db()->fetchAssociative(
                "SELECT pp.id, pp.product_id FROM product_people pp JOIN product p ON p.id = pp.product_id
                 WHERE pp.people_id = ? AND pp.supplier_sku = ? AND pp.role = 'supplier' AND p.company_id = ?
                 ORDER BY pp.priority, pp.id LIMIT 1",
                [$supplierId, $item->getSupplierCode(), $companyId]
            );
            if ($link) {
                $product = $this->manager->getRepository(Product::class)->find((int) $link['product_id']);
                if ($product instanceof Product) {
                    // Plain SQL: this runs from the sync command too, where there is no user for the entity checks.
                    $this->db()->executeStatement(
                        'UPDATE product_people SET cost_price = ?, updated_at = NOW() WHERE id = ?',
                        [$this->roundedCost($item), (int) $link['id']]
                    );
                    $this->markConfirmed($item, $product, 'supplier_sku');

                    return;
                }
            }
        }

        if ($supplierId > 0 && $item->getSupplierCode() !== '' && $this->db()->fetchOne(
            "SELECT 1 FROM invoice_tax_item WHERE company_id = ? AND supplier_id = ? AND supplier_code = ? AND match_status = 'supply' LIMIT 1",
            [$companyId, $supplierId, $item->getSupplierCode()]
        )) {
            $this->markSupply($item, 'supplier_sku');

            return;
        }

        $item->setSuggestions($this->suggestions($item));

        // 2. The barcode points to a single product of the company.
        $eanProductId = PurchaseItemMatchRules::uniqueEanProduct($item->getSuggestions());
        $eanProduct = $eanProductId ? $this->manager->getRepository(Product::class)->find($eanProductId) : null;
        if ($eanProduct instanceof Product) {
            $this->upsertSupplierCost($item, $eanProduct);
            $this->markConfirmed($item, $eanProduct, 'ean');

            return;
        }

        $first = $item->getSuggestions()[0] ?? null;
        $item->setProduct(null)
            ->setMatchStatus($first ? InvoiceTaxItem::SUGGESTED : InvoiceTaxItem::PENDING)
            ->setMatchSource($first['source'] ?? null);
    }

    /** Candidates: EAN (rule 2) first, then similar names (rule 3). @return list<array{id:int,name:string,score:float,source:string}> */
    public function suggestions(InvoiceTaxItem $item): array
    {
        $companyId = (int) $item->getCompany()?->getId();
        $found = [];
        if ($item->getEan()) {
            $rows = $this->db()->fetchAllAssociative(
                'SELECT DISTINCT p.id, p.product AS name FROM product_barcode b JOIN product p ON p.id = b.product_id
                 WHERE b.code = ? AND p.company_id = ? AND p.active = 1 ORDER BY p.id LIMIT 5',
                [$item->getEan(), $companyId]
            );
            foreach ($rows as $row) {
                $found[(int) $row['id']] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'score' => 1.0, 'source' => 'ean'];
            }
        }

        $words = PurchaseItemMatchRules::searchWords($item->getDescription());
        if ($words !== []) {
            $where = implode(' OR ', array_fill(0, count($words), 'p.product LIKE ?'));
            $rows = $this->db()->fetchAllAssociative(
                "SELECT p.id, p.product AS name FROM product p WHERE p.company_id = ? AND p.active = 1 AND ($where) LIMIT 300",
                array_merge([$companyId], array_map(static fn (string $word): string => '%' . $word . '%', $words))
            );
            $rows = PurchaseItemMatchRules::withNcm($rows, $this->productNcms(array_column($rows, 'id')));
            foreach (PurchaseItemMatchRules::rank($item->getDescription(), $item->getNcm(), $rows) as $candidate) {
                $found[$candidate['id']] ??= $candidate + ['source' => 'name'];
            }
        }

        return array_slice(array_values($found), 0, PurchaseItemMatchRules::MAX_CANDIDATES);
    }

    /**
     * NCM of the candidate products: product id => ncm. The product has no NCM column; it lives in extra_data
     * (context "Fiscal", entity "Product", field "ncm"), as written by api-platform-integration ProductNcmService (#611).
     *
     * @param list<int|string> $productIds
     * @return array<int, string>
     */
    private function productNcms(array $productIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db()->fetchAllAssociative(
            sprintf(
                "SELECT de.entity_id AS product_id, de.data_value AS ncm FROM extra_data de
                 JOIN extra_fields ef ON ef.id = de.extra_fields_id
                 WHERE ef.context = 'Fiscal' AND ef.field_name = 'ncm' AND de.entity_name = 'Product'
                   AND de.data_value <> '' AND de.entity_id IN (%s)",
                implode(',', array_fill(0, count($ids), '?'))
            ),
            $ids
        );
        $ncms = [];
        foreach ($rows as $row) {
            $ncms[(int) $row['product_id']] = (string) $row['ncm'];
        }

        return $ncms;
    }

    /**
     * Human confirmation: links the item to a product (or a new one), writes product_people with the cost paid and
     * creates the purchase order of the NF-e or appends the item to it. $received is kept for API compatibility: that
     * order is born open whatever $received says; stock only comes in at the receiving check.
     *
     * $supply marks the item as a company supply/expense instead of linking it to a product.
     *
     * @return array{item:int,product:?int,status:string,order:?int,warning?:string}
     */
    public function confirm(InvoiceTaxItem $item, ?Product $product, bool $createProduct, bool $received, bool $supply = false): array
    {
        if ($supply) {
            if ($product instanceof Product || $createProduct) {
                throw new \InvalidArgumentException('Insumo não tem produto: envie só "supply".');
            }

            return $this->confirmSupply($item);
        }
        $this->warning = null;
        if (!$product instanceof Product && !$createProduct) {
            throw new \InvalidArgumentException('Informe o produto ou peça para criar um produto novo.');
        }
        $company = $item->getCompany();
        if ($product instanceof Product && $product->getCompany()?->getId() !== $company?->getId()) {
            throw new \InvalidArgumentException('O produto não é desta empresa.');
        }
        $previous = $item->isConfirmed() ? $item->getProduct() : null;
        $source = 'manual';
        if (!$product instanceof Product) {
            $product = $this->createProduct($item);
            $source = 'new_product';
        } elseif (in_array($product->getId(), array_column($item->getSuggestions() ?? [], 'id'), true)) {
            $suggestion = array_values(array_filter($item->getSuggestions(), static fn (array $s): bool => $s['id'] === $product->getId()))[0];
            $source = $suggestion['source'];
        }

        $this->saveSupplierLink($item, $product);
        $replaced = $previous instanceof Product && $previous->getId() !== $product->getId();
        if ($replaced) {
            $this->removeSupplierLink($item, $previous);
        }
        $this->markConfirmed($item, $product, $source);
        $this->manager->flush();
        if ($replaced) {
            $this->replaceOrderLineProduct($item, $previous, $product);
        }

        $order = null;
        $invoice = $item->getInvoiceTax();
        if ($invoice instanceof InvoiceTax) {
            $order = $this->ensurePurchaseOrder($invoice);
        }

        return ['item' => (int) $item->getId(), 'product' => (int) $product->getId(), 'status' => $item->getMatchStatus(), 'order' => $order?->getId()]
            + ($this->warning !== null ? ['warning' => $this->warning] : []);
    }

    /** @return array{item:int,product:null,status:string,order:?int} */
    private function confirmSupply(InvoiceTaxItem $item): array
    {
        if ($item->isConfirmed()) {
            throw new \InvalidArgumentException('Este item já está vinculado a um produto e não pode ser marcado como insumo.');
        }
        if (!$item->isSupply()) {
            $this->markSupply($item, 'manual');
            $this->manager->flush();
        }

        // An order that already exists only has its "items waiting" note refreshed.
        $invoice = $item->getInvoiceTax();
        $order = $invoice instanceof InvoiceTax ? $this->ensurePurchaseOrder($invoice) : null;

        return ['item' => (int) $item->getId(), 'product' => null, 'status' => $item->getMatchStatus(), 'order' => $order?->getId()];
    }

    private function markSupply(InvoiceTaxItem $item, string $source): void
    {
        $item->setProduct(null)
            ->setSuggestions([])
            ->setMatchStatus(InvoiceTaxItem::SUPPLY)
            ->setMatchSource($source)
            ->setConfirmedAt(new \DateTime());
    }

    /** The item was matched to the wrong product: its supplier link must not bring the next NF-e to it. */
    private function removeSupplierLink(InvoiceTaxItem $item, Product $previous): void
    {
        $supplier = $item->getSupplier();
        if (!$supplier instanceof People) {
            return;
        }
        $code = $item->getSupplierCode();
        // Without a cProd the link is shared by every item of that supplier and product: keep it while one uses it.
        if ($code === '') {
            foreach ($this->manager->getRepository(InvoiceTaxItem::class)->findBy(['product' => $previous, 'supplier' => $supplier]) as $other) {
                if ($other->getId() !== $item->getId() && $other->isConfirmed()) {
                    return;
                }
            }
        }
        $links = $this->manager->getRepository(ProductPeople::class)->findBy([
            'product' => $previous, 'people' => $supplier, 'role' => 'supplier', 'supplierSku' => $code !== '' ? $code : null,
        ]);
        foreach ($links as $link) {
            $this->manager->remove($link);
        }
    }

    /**
     * Moves the purchase order line of the item to the new product. When the order was already received, the stock
     * that came in for the old product (StockMovement/stock_moved of api-platform-products) goes to the new one.
     */
    private function replaceOrderLineProduct(InvoiceTaxItem $item, Product $previous, Product $product): void
    {
        $invoice = $item->getInvoiceTax();
        $order = $invoice instanceof InvoiceTax ? $this->purchaseOrderOf($invoice) : null;
        if (!$order instanceof Order) {
            return;
        }
        $lines = array_filter(
            $this->manager->getRepository(OrderProduct::class)->findBy(['order' => $order]),
            static fn (OrderProduct $line): bool => PurchaseItemMatchRules::lineItemNumber($line->getComment()) === $item->getItemNumber()
        );
        foreach ($lines as $line) {
            $this->manager->wrapInTransaction(function () use ($line, $previous, $product): void {
                $moves = $this->stockMoves((int) $line->getId());
                $line->setProduct($product);
                if ($moves === [] && $product->getDefaultInInventory()) {
                    $line->setInInventory($product->getDefaultInInventory());
                }
                $this->manager->flush();
                foreach ($moves as $move) {
                    $this->addStock($move['inventory'], (int) $previous->getId(), -$move['delta']);
                    $this->addStock($move['inventory'], (int) $product->getId(), $move['delta']);
                }
            });
        }
        // The counters listener only sees the new product of the line.
        $this->counters?->refresh((int) $item->getCompany()?->getId(), false, [(int) $previous->getId(), (int) $product->getId()]);
    }

    /** @return list<array{inventory:int,delta:float}> */
    private function stockMoves(int $lineId): array
    {
        $rows = $this->db()->fetchAllKeyValue(
            "SELECT ef.field_name, ed.data_value FROM extra_data ed JOIN extra_fields ef ON ef.id = ed.extra_fields_id
             WHERE ef.context = 'StockMovement' AND ed.entity_name = 'OrderProduct' AND ed.entity_id = ?",
            [(string) $lineId]
        );

        return isset($rows['stock_reverted']) ? [] : PurchaseItemMatchRules::stockMoves($rows['stock_moved'] ?? null);
    }

    private function addStock(int $inventoryId, int $productId, float $delta): void
    {
        $this->db()->executeStatement(
            'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum)
             VALUES (?, ?, ?, 0, 0, 0, 0, 0) ON DUPLICATE KEY UPDATE available = available + VALUES(available)',
            [$inventoryId, $productId, $delta]
        );
    }

    /**
     * Purchase order of the NF-e (one per NF-e, found again through order_invoice_tax), dated at the NF-e issue date,
     * with one line per confirmed item at the net unit cost paid. Confirmed items not yet in the order are appended.
     * Born open (awaiting delivery): the supplier issues the NF-e days before the goods arrive, and stock only comes
     * in after the receiving check (Kim, 2026-12-31). The importer never changes the status of an existing order.
     */
    public function ensurePurchaseOrder(InvoiceTax $invoice): ?Order
    {
        $pending = $this->awaitingDeliveryStatus();
        $items = $this->manager->getRepository(InvoiceTaxItem::class)->findBy(['invoiceTax' => $invoice], ['itemNumber' => 'ASC']);
        $confirmed = array_values(array_filter($items, static fn (InvoiceTaxItem $item): bool => $item->isConfirmed() && $item->getProduct() instanceof Product));

        $order = $this->purchaseOrderOf($invoice);
        if (!$order instanceof Order) {
            if ($confirmed === []) {
                return null;
            }
            $order = new Order();
            $order->setStatus($pending);
            $order->setProvider($invoice->getProvider());
            $order->setClient($invoice->getCompany());
            $order->setPayer($invoice->getCompany());
            $order->setOrderType(Order::ORDER_TYPE_PURCHASE);
            $order->setApp(self::ORDER_APP);
            $order->setOrderDate($this->issuedAt($invoice) ?? new \DateTime());
            $order->setAlterDate(new \DateTime());
            $order->setPrice(0);
            $order->addOtherInformations('purchase_invoice', ['invoice_tax_id' => $invoice->getId(), 'invoice_key' => $invoice->getInvoiceKey()]);
            $this->manager->persist($order);

            $link = new OrderInvoiceTax();
            $link->setOrder($order);
            $link->setInvoiceTax($invoice);
            $link->setInvoiceType(self::NFE_MODEL);
            $link->setIssuer($invoice->getProvider());
            $this->manager->persist($link);
            $this->manager->flush();
        }

        $existing = $this->db()->fetchFirstColumn('SELECT comment FROM order_product WHERE order_id = ?', [(int) $order->getId()]);
        $missing = PurchaseItemMatchRules::itemsMissingFromOrder(
            array_map(static fn (InvoiceTaxItem $item): int => $item->getItemNumber(), $confirmed),
            $existing
        );
        $productStatus = $missing !== [] ? $this->statusService->discoveryStatus('open', 'open', 'order_product') : null;
        $total = (float) $order->getPrice();
        foreach ($confirmed as $item) {
            if (!in_array($item->getItemNumber(), $missing, true)) {
                continue;
            }
            $cost = (float) ($item->getUnitCost() ?? 0);
            $quantity = (float) $item->getQuantity();
            $line = new OrderProduct();
            $line->setOrder($order);
            $line->setProduct($item->getProduct());
            $line->setStatus($productStatus);
            $line->setQuantity($quantity);
            $line->setPrice(round($cost, 4));
            $line->setTotal(round($cost * $quantity, 2));
            $line->setComment(PurchaseItemMatchRules::lineComment($item->getItemNumber(), $item->getSupplierCode(), $item->getDescription()));
            if ($item->getProduct()?->getDefaultInInventory()) {
                $line->setInInventory($item->getProduct()->getDefaultInInventory());
            }
            $order->addOrderProduct($line);
            $this->manager->persist($line);
            $total += round($cost * $quantity, 2);
        }
        $order->setPrice(round($total, 2));
        $unmatched = count($items) - count($confirmed)
            - count(array_filter($items, static fn (InvoiceTaxItem $item): bool => $item->isSupply()));
        $order->setComments(sprintf(
            'Compra pela NF-e %s (chave %s).%s',
            $invoice->getInvoiceNumber(),
            $invoice->getInvoiceKey(),
            $unmatched > 0 ? sprintf(' %d de %d itens aguardando conciliação com produto.', $unmatched, count($items)) : ''
        ));
        $this->manager->flush();
        $this->notes?->record($invoice, $order);

        return $order;
    }

    /** Open purchase order: goods not received yet; the receiving check closes it and moves the stock. */
    public function awaitingDeliveryStatus(): Status
    {
        return $this->statusService->discoveryStatus('open', 'waiting delivery', 'order');
    }

    public function purchaseOrderOf(InvoiceTax $invoice): ?Order
    {
        foreach ($this->manager->getRepository(OrderInvoiceTax::class)->findBy(['invoiceTax' => $invoice]) as $link) {
            $order = $link->getOrder();
            if ($order instanceof Order && $order->getOrderType() === Order::ORDER_TYPE_PURCHASE) {
                return $order;
            }
        }

        return null;
    }

    /** NF-e issue date (ide/dhEmi) read from the stored XML; null when unreadable. */
    private function issuedAt(InvoiceTax $invoice): ?\DateTime
    {
        try {
            $issuedAt = $this->parser->parse((string) $invoice->getFile()?->getContent(true))['issuedAt'];
        } catch (\RuntimeException) {
            return null;
        }

        return $issuedAt ? new \DateTime($issuedAt) : null;
    }

    /**
     * Automatic link (rule 2): supplier + cProd -> product with the cost paid, so the next NF-e comes by rule 1.
     * Plain SQL for the same reason as rule 1 (no user in the sync command).
     */
    private function upsertSupplierCost(InvoiceTaxItem $item, Product $product): void
    {
        $supplierId = (int) $item->getSupplier()?->getId();
        if ($supplierId <= 0 || $item->getSupplierCode() === '') {
            return;
        }
        $this->db()->executeStatement(
            "INSERT INTO product_people (product_id, people_id, role, cost_price, supplier_sku, priority, created_at, updated_at)
             VALUES (?, ?, 'supplier', ?, ?, 1, NOW(), NOW())
             ON DUPLICATE KEY UPDATE cost_price = VALUES(cost_price), updated_at = NOW()",
            [(int) $product->getId(), $supplierId, $this->roundedCost($item), $item->getSupplierCode()]
        );
    }

    private function saveSupplierLink(InvoiceTaxItem $item, Product $product): void
    {
        $supplier = $item->getSupplier();
        if (!$supplier instanceof People) {
            return;
        }
        // One link per supplier code: the same supplier may sell the product under two cProd (e.g. different
        // packages), and overwriting the code would make rule 1 miss the other one. A link without a code is reused.
        $repository = $this->manager->getRepository(ProductPeople::class);
        $criteria = ['product' => $product, 'people' => $supplier, 'role' => 'supplier'];
        $code = $item->getSupplierCode();
        $link = $code !== ''
            ? ($repository->findOneBy($criteria + ['supplierSku' => $code]) ?? $repository->findOneBy($criteria + ['supplierSku' => null]))
            : $repository->findOneBy($criteria);
        if (!$link instanceof ProductPeople) {
            $link = (new ProductPeople())->setProduct($product)->setPeople($supplier)->setRole('supplier');
        }
        $link->setSupplierSku($code !== '' ? $code : $link->getSupplierSku());
        $link->setCostPrice($this->roundedCost($item));
        $this->manager->persist($link);
    }

    private function createProduct(InvoiceTaxItem $item): Product
    {
        $unitRepository = $this->manager->getRepository(ProductUnity::class);
        $unit = ($item->getUnit() ? $unitRepository->findOneBy(['productUnit' => strtoupper($item->getUnit())]) : null)
            ?: $unitRepository->findOneBy(['productUnit' => 'UN']);
        if (!$unit instanceof ProductUnity) {
            throw new \RuntimeException('Unidade "UN" não encontrada para criar o produto.');
        }
        $product = new Product();
        $product->setCompany($item->getCompany());
        $product->setProduct($item->getDescription());
        $product->setDescription('');
        $product->setType('product');
        $product->setProductUnit($unit);
        $this->manager->persist($product);
        $this->manager->flush();
        if ($item->getEan()) {
            $this->addBarcode($product, $item->getEan());
        }

        return $product;
    }

    /** A barcode belongs to only one product of each company (app-community#2343): a taken one is left out. */
    private function addBarcode(Product $product, string $code): void
    {
        $other = $this->db()->fetchAssociative(
            "SELECT p.id, p.product AS name FROM product own
               JOIN product p ON p.company_id = own.company_id AND p.id <> own.id
               JOIN product_barcode b ON b.product_id = p.id
              WHERE own.id = ? AND TRIM(LEADING '0' FROM b.code) = ?
              ORDER BY p.id LIMIT 1",
            [(int) $product->getId(), ltrim($code, '0')]
        );
        if ($other) {
            $this->warning = sprintf('Este código de barras já está no produto #%d %s.', $other['id'], $other['name']);
            $this->logger?->warning($this->warning, ['product_id' => $product->getId(), 'code' => $code]);

            return;
        }
        $this->db()->executeStatement(
            "INSERT INTO product_barcode (product_id, variation_id, code, source, created_at) VALUES (?, '', ?, 'nfe', NOW())",
            [(int) $product->getId(), $code]
        );
        // Database lock of api-platform-products, for databases where its triggers do not exist.
        if (class_exists(\ControleOnline\Service\ProductBarcodeRule::class)) {
            (new \ControleOnline\Service\ProductBarcodeRule())->sync($this->db(), (int) $product->getId());
        }
    }

    private function markConfirmed(InvoiceTaxItem $item, Product $product, string $source): void
    {
        $item->setProduct($product)
            ->setMatchStatus(InvoiceTaxItem::CONFIRMED)
            ->setMatchSource($source)
            ->setConfirmedAt(new \DateTime());
    }

    /** product_people.cost_price has 2 decimals. */
    private function roundedCost(InvoiceTaxItem $item): ?string
    {
        $cost = $item->getUnitCost();

        return $cost === null ? null : number_format((float) $cost, 2, '.', '');
    }

    private function db(): Connection
    {
        return $this->manager->getConnection();
    }
}
