<?php
declare(strict_types=1);

namespace DoctrineMigrations\Accounting;

use ControleOnline\Migration\TenantAwareMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Manager home entry of the purchase NF-e reconciliation and its pt-BR texts, store accounting / type purchases
 * (ControleOnline/ui-accounting#17). A text already revised by someone is kept.
 */
final class Version20261231120000 extends TenantAwareMigration
{
    private const ROUTE = 'PurchaseInvoicesPage';
    private const MENU_KEY = 'purchase_invoices';

    /** @var array<string, string> */
    private const TEXTS = [
        'invoicesTitle' => 'NF-e de compra',
        'itemsTitle' => 'Itens da NF-e',
        'statusAll' => 'Todas',
        'statusPending' => 'Sem vínculo',
        'statusSuggested' => 'Com sugestão',
        'statusConfirmed' => 'Conciliadas',
        'invoicePending' => 'A conciliar',
        'invoicePartial' => 'Parcial',
        'invoiceConfirmed' => 'Conciliada',
        'itemPending' => 'Sem vínculo',
        'itemSuggested' => 'Sugestão',
        'itemConfirmed' => 'Conciliado',
        'progress' => '{confirmed} de {total} itens conciliados',
        'invoiceNumber' => 'NF-e {number}',
        'unknownSupplier' => 'Fornecedor não informado',
        'onlySupplier' => 'Só este fornecedor',
        'clearSupplier' => 'Fornecedor: {name} ✕',
        'emptyInvoices' => 'Nenhuma NF-e de compra neste filtro',
        'noCompany' => 'Selecione uma empresa',
        'loadError' => 'Não foi possível carregar',
        'retry' => 'Tentar de novo',
        'previous' => 'Anterior',
        'next' => 'Próxima',
        'page' => 'Página {page} de {pages}',
        'code' => 'Código {code}',
        'ean' => 'EAN {ean}',
        'ncm' => 'NCM {ncm}',
        'quantity' => '{quantity} {unit} × {price} = {total}',
        'suggestion' => 'Sugestão: {name}',
        'sourceEan' => 'código de barras',
        'sourceName' => 'nome parecido',
        'linkedProduct' => 'Produto: {name}',
        'appliedCost' => 'Preço de compra aplicado: {cost}',
        'paidCost' => 'Custo pago por unidade: {cost}',
        'confirm' => 'Confirmar',
        'chooseOther' => 'Escolher outro produto',
        'changeProduct' => 'Trocar produto',
        'createProduct' => 'Criar produto',
        'createConfirm' => 'Criar o produto "{name}" a partir deste item?',
        'cancel' => 'Cancelar',
        'searchPlaceholder' => 'Buscar produto pelo nome',
        'search' => 'Buscar',
        'candidates' => 'Candidatos',
        'noProducts' => 'Nenhum produto encontrado',
        'received' => 'Mercadoria recebida (dar entrada no estoque ao confirmar o último item)',
        'confirmed' => 'Item conciliado',
        'orderCreated' => 'Item conciliado. Pedido de compra #{order}',
        'openOrder' => 'Ver pedido de compra #{order}',
    ];

    public function getDescription(): string
    {
        return 'Seed the purchase NF-e menu entry and the accounting/purchases translations';
    }

    public function up(Schema $schema): void
    {
        $this->seedMenu();
        foreach (self::TEXTS as $key => $text) {
            $this->addSql(
                "INSERT INTO translate (people_id, store, type, lang_id, translate_key, translate, revised)
                 SELECT p.id, 'accounting', 'purchases', l.id, :tkey, :text, 1
                 FROM language l JOIN people p ON p.id = 1
                 WHERE LOWER(l.language) = 'pt-br'
                 ON DUPLICATE KEY UPDATE translate = IF(revised = 1, translate, VALUES(translate)), revised = 1",
                ['tkey' => $key, 'text' => $text]
            );
        }
    }

    private function seedMenu(): void
    {
        $route = ['module_name' => 'ui-accounting', 'route' => self::ROUTE, 'color' => '#0891B2', 'icon' => 'file-text'];

        $this->addSql(
            'INSERT INTO module (name, color, icon, description)
             SELECT :module_name, :color, :icon, :description
             WHERE NOT EXISTS (SELECT 1 FROM module WHERE name = :module_name)',
            ['module_name' => 'ui-accounting', 'color' => '#0891B2', 'icon' => 'file-text', 'description' => 'Modulo fiscal do app.']
        );
        $this->addSql(
            'INSERT INTO routes (module_id, route, color, icon)
             SELECT module.id, :route, :color, :icon FROM module
             WHERE module.name = :module_name
               AND NOT EXISTS (SELECT 1 FROM routes WHERE route = :route)
             LIMIT 1',
            $route
        );
        $this->addSql(
            'INSERT INTO menu (category_id, menu, route_id, menu_key, app_type, menu_type, route_params, sort_order, enabled)
             SELECT category.id, :menu, routes.id, :menu_key, :app_type, :menu_type, NULL, 30, 1
             FROM category
             INNER JOIN people_domain ON people_domain.people_id = category.company_id
             INNER JOIN routes ON routes.route = :route
             WHERE people_domain.domain = :domain
               AND category.context = :category_context
               AND category.name = :category_name
               AND NOT EXISTS (
                   SELECT 1 FROM menu
                   WHERE app_type = :app_type AND menu_type = :menu_type AND menu_key = :menu_key
               )
             LIMIT 1',
            [
                'menu' => 'NF-e de compra',
                'menu_key' => self::MENU_KEY,
                'app_type' => 'MANAGER',
                'menu_type' => 'home',
                'route' => self::ROUTE,
                'domain' => $this->resolveExecutionDomain(),
                'category_context' => 'menu',
                'category_name' => 'Financeiro',
            ]
        );
        foreach (['owner', 'director', 'manager'] as $linkType) {
            $this->addSql(
                'INSERT INTO menu_link_type (menu_id, link_type)
                 SELECT menu.id, :link_type FROM menu
                 WHERE menu.app_type = :app_type AND menu.menu_type = :menu_type AND menu.menu_key = :menu_key
                   AND NOT EXISTS (
                       SELECT 1 FROM menu_link_type existing_link
                       WHERE existing_link.menu_id = menu.id AND existing_link.link_type = :link_type
                   )',
                ['link_type' => $linkType, 'app_type' => 'MANAGER', 'menu_type' => 'home', 'menu_key' => self::MENU_KEY]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SELECT 1');
    }
}
