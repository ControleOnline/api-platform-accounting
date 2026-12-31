<?php

namespace ControleOnline\Entity;

use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ControleOnline\Controller\PurchaseItemCandidatesAction;
use ControleOnline\Controller\PurchaseItemConfirmAction;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * One item (det/prod) of a purchase NF-e, waiting for or already reconciled with an ERP product
 * (api-platform-accounting#68). Only a confirmed item feeds the product cost (product_people.cost_price).
 */
#[ApiResource(
    operations: [
        new GetCollection(order: ['id' => 'ASC'], security: 'is_granted(\'ROLE_HUMAN\')'),
        new Get(security: 'is_granted(\'ROLE_HUMAN\')', requirements: ['id' => '\\d+']),
        new Get(
            name: 'invoice_tax_item_candidates',
            uriTemplate: '/invoice_tax_items/{id}/candidates',
            requirements: ['id' => '\\d+'],
            controller: PurchaseItemCandidatesAction::class,
            read: false,
            output: false,
            security: 'is_granted(\'ROLE_HUMAN\')'
        ),
        new Post(
            name: 'invoice_tax_item_confirm',
            uriTemplate: '/invoice_tax_items/{id}/confirm',
            requirements: ['id' => '\\d+'],
            controller: PurchaseItemConfirmAction::class,
            read: false,
            deserialize: false,
            output: false,
            security: 'is_granted(\'ROLE_HUMAN\')'
        ),
    ],
    normalizationContext: ['groups' => ['invoice_tax_item:read']],
)]
#[ApiFilter(SearchFilter::class, properties: ['id' => 'exact', 'invoiceTax' => 'exact', 'company' => 'exact', 'supplier' => 'exact', 'matchStatus' => 'exact', 'product' => 'exact', 'description' => 'partial', 'supplierCode' => 'exact', 'ean' => 'exact'])]
#[ApiFilter(OrderFilter::class, properties: ['id', 'itemNumber'])]
#[ORM\Table(name: 'invoice_tax_item')]
#[ORM\UniqueConstraint(name: 'uniq_invoice_tax_item', columns: ['invoice_tax_id', 'item_number'])]
#[ORM\Index(name: 'idx_invoice_tax_item_company_status', columns: ['company_id', 'match_status'])]
#[ORM\Index(name: 'idx_invoice_tax_item_supplier_code', columns: ['supplier_id', 'supplier_code'])]
#[ORM\Entity]
class InvoiceTaxItem
{
    public const PENDING = 'pending';
    public const SUGGESTED = 'suggested';
    public const CONFIRMED = 'confirmed';
    /** Company supply or expense: no product, no order line, no stock. */
    public const SUPPLY = 'supply';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    #[Groups(['invoice_tax_item:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: InvoiceTax::class, inversedBy: 'items')]
    #[ORM\JoinColumn(name: 'invoice_tax_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Groups(['invoice_tax_item:read'])]
    private ?InvoiceTax $invoiceTax = null;

    #[ORM\ManyToOne(targetEntity: People::class)]
    #[ORM\JoinColumn(name: 'company_id', referencedColumnName: 'id', nullable: false)]
    #[Groups(['invoice_tax_item:read'])]
    private ?People $company = null;

    #[ORM\ManyToOne(targetEntity: People::class)]
    #[ORM\JoinColumn(name: 'supplier_id', referencedColumnName: 'id', nullable: true)]
    #[Groups(['invoice_tax_item:read'])]
    private ?People $supplier = null;

    #[ORM\Column(name: 'item_number', type: 'integer')]
    #[Groups(['invoice_tax_item:read'])]
    private int $itemNumber = 0;

    #[ORM\Column(name: 'supplier_code', type: 'string', length: 100)]
    #[Groups(['invoice_tax_item:read'])]
    private string $supplierCode = '';

    #[ORM\Column(name: 'ean', type: 'string', length: 14, nullable: true)]
    #[Groups(['invoice_tax_item:read'])]
    private ?string $ean = null;

    #[ORM\Column(name: 'description', type: 'string', length: 255)]
    #[Groups(['invoice_tax_item:read'])]
    private string $description = '';

    #[ORM\Column(name: 'ncm', type: 'string', length: 10, nullable: true)]
    #[Groups(['invoice_tax_item:read'])]
    private ?string $ncm = null;

    #[ORM\Column(name: 'cfop', type: 'string', length: 4, nullable: true)]
    #[Groups(['invoice_tax_item:read'])]
    private ?string $cfop = null;

    #[ORM\Column(name: 'unit', type: 'string', length: 10, nullable: true)]
    #[Groups(['invoice_tax_item:read'])]
    private ?string $unit = null;

    #[ORM\Column(name: 'quantity', type: 'decimal', precision: 15, scale: 4)]
    #[Groups(['invoice_tax_item:read'])]
    private string $quantity = '0';

    #[ORM\Column(name: 'unit_price', type: 'decimal', precision: 21, scale: 10)]
    #[Groups(['invoice_tax_item:read'])]
    private string $unitPrice = '0';

    #[ORM\Column(name: 'total', type: 'decimal', precision: 15, scale: 2)]
    #[Groups(['invoice_tax_item:read'])]
    private string $total = '0';

    #[ORM\Column(name: 'discount', type: 'decimal', precision: 15, scale: 2)]
    #[Groups(['invoice_tax_item:read'])]
    private string $discount = '0';

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(name: 'product_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['invoice_tax_item:read'])]
    private ?Product $product = null;

    /** pending (no candidate), suggested (EAN or name candidates), confirmed (feeds the cost) or supply (no product). */
    #[ORM\Column(name: 'match_status', type: 'string', length: 12)]
    #[Groups(['invoice_tax_item:read'])]
    private string $matchStatus = self::PENDING;

    /** supplier_sku, ean, name, manual or new_product. */
    #[ORM\Column(name: 'match_source', type: 'string', length: 20, nullable: true)]
    #[Groups(['invoice_tax_item:read'])]
    private ?string $matchSource = null;

    /** Suggested products: [{id, name, score, source}]. */
    #[ORM\Column(name: 'suggestions', type: 'json', nullable: true)]
    #[Groups(['invoice_tax_item:read'])]
    private ?array $suggestions = null;

    #[ORM\Column(name: 'confirmed_at', type: 'datetime', nullable: true)]
    #[Groups(['invoice_tax_item:read'])]
    private ?\DateTimeInterface $confirmedAt = null;

    #[ORM\Column(name: 'created_at', type: 'datetime')]
    #[Groups(['invoice_tax_item:read'])]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int { return $this->id; }
    public function getInvoiceTax(): ?InvoiceTax { return $this->invoiceTax; }
    public function setInvoiceTax(?InvoiceTax $invoiceTax): self { $this->invoiceTax = $invoiceTax; return $this; }
    public function getCompany(): ?People { return $this->company; }
    public function setCompany(?People $company): self { $this->company = $company; return $this; }
    public function getSupplier(): ?People { return $this->supplier; }
    public function setSupplier(?People $supplier): self { $this->supplier = $supplier; return $this; }
    public function getItemNumber(): int { return $this->itemNumber; }
    public function setItemNumber(int $itemNumber): self { $this->itemNumber = $itemNumber; return $this; }
    public function getSupplierCode(): string { return $this->supplierCode; }
    public function setSupplierCode(string $supplierCode): self { $this->supplierCode = mb_substr($supplierCode, 0, 100); return $this; }
    public function getEan(): ?string { return $this->ean; }
    public function setEan(?string $ean): self { $this->ean = $ean; return $this; }
    public function getDescription(): string { return $this->description; }
    public function setDescription(string $description): self { $this->description = mb_substr($description, 0, 255); return $this; }
    public function getNcm(): ?string { return $this->ncm; }
    public function setNcm(?string $ncm): self { $this->ncm = $ncm; return $this; }
    public function getCfop(): ?string { return $this->cfop; }
    public function setCfop(?string $cfop): self { $this->cfop = $cfop; return $this; }
    public function getUnit(): ?string { return $this->unit; }
    public function setUnit(?string $unit): self { $this->unit = $unit !== null ? mb_substr($unit, 0, 10) : null; return $this; }
    public function getQuantity(): string { return $this->quantity; }
    public function setQuantity(string $quantity): self { $this->quantity = $quantity; return $this; }
    public function getUnitPrice(): string { return $this->unitPrice; }
    public function setUnitPrice(string $unitPrice): self { $this->unitPrice = $unitPrice; return $this; }
    public function getTotal(): string { return $this->total; }
    public function setTotal(string $total): self { $this->total = $total; return $this; }
    public function getDiscount(): string { return $this->discount; }
    public function setDiscount(string $discount): self { $this->discount = $discount; return $this; }
    public function getProduct(): ?Product { return $this->product; }
    public function setProduct(?Product $product): self { $this->product = $product; return $this; }
    public function getMatchStatus(): string { return $this->matchStatus; }
    public function setMatchStatus(string $matchStatus): self { $this->matchStatus = $matchStatus; return $this; }
    public function getMatchSource(): ?string { return $this->matchSource; }
    public function setMatchSource(?string $matchSource): self { $this->matchSource = $matchSource; return $this; }
    public function getSuggestions(): ?array { return $this->suggestions; }
    public function setSuggestions(?array $suggestions): self { $this->suggestions = $suggestions; return $this; }
    public function getConfirmedAt(): ?\DateTimeInterface { return $this->confirmedAt; }
    public function setConfirmedAt(?\DateTimeInterface $confirmedAt): self { $this->confirmedAt = $confirmedAt; return $this; }
    public function getCreatedAt(): \DateTimeInterface { return $this->createdAt; }

    // Names embedded so the screens do not have to resolve each IRI.
    #[Groups(['invoice_tax_item:read'])]
    public function getSupplierName(): ?string
    {
        return $this->supplier ? ($this->supplier->getAlias() ?: $this->supplier->getName()) : null;
    }

    #[Groups(['invoice_tax_item:read'])]
    public function getProductName(): ?string
    {
        return $this->product?->getProduct();
    }

    #[Groups(['invoice_tax_item:read'])]
    public function getInvoiceNumber(): ?int
    {
        $number = $this->invoiceTax?->getInvoiceNumber();

        return $number === null ? null : (int) $number;
    }

    public function isConfirmed(): bool
    {
        return $this->matchStatus === self::CONFIRMED;
    }

    public function isSupply(): bool
    {
        return $this->matchStatus === self::SUPPLY;
    }

    /** Net unit cost paid ((vProd - vDesc) / qCom). */
    #[Groups(['invoice_tax_item:read'])]
    public function getUnitCost(): ?string
    {
        return \ControleOnline\Service\Fiscal\PurchaseItemParser::unitCost([
            'quantity' => $this->quantity,
            'total' => $this->total,
            'discount' => $this->discount,
        ]);
    }
}
