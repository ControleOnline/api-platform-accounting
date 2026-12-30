<?php
declare(strict_types=1);

namespace DoctrineMigrations\Accounting;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Items of purchase NF-e and their reconciliation with ERP products (api-platform-accounting#68). */
final class Version20261229120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create invoice_tax_item (purchase NF-e items reconciled with products)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS `invoice_tax_item` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `invoice_tax_id` INT NOT NULL,
  `company_id` INT NOT NULL,
  `supplier_id` INT DEFAULT NULL,
  `item_number` INT NOT NULL,
  `supplier_code` VARCHAR(100) NOT NULL,
  `ean` VARCHAR(14) DEFAULT NULL,
  `description` VARCHAR(255) NOT NULL,
  `ncm` VARCHAR(10) DEFAULT NULL,
  `cfop` VARCHAR(4) DEFAULT NULL,
  `unit` VARCHAR(10) DEFAULT NULL,
  `quantity` DECIMAL(15,4) NOT NULL DEFAULT 0,
  `unit_price` DECIMAL(21,10) NOT NULL DEFAULT 0,
  `total` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `discount` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `product_id` INT DEFAULT NULL,
  `match_status` VARCHAR(12) NOT NULL DEFAULT \'pending\',
  `match_source` VARCHAR(20) DEFAULT NULL,
  `suggestions` JSON DEFAULT NULL,
  `confirmed_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_invoice_tax_item` (`invoice_tax_id`, `item_number`),
  KEY `idx_invoice_tax_item_company_status` (`company_id`, `match_status`),
  KEY `idx_invoice_tax_item_supplier_code` (`supplier_id`, `supplier_code`),
  KEY `idx_invoice_tax_item_product` (`product_id`),
  CONSTRAINT `fk_invoice_tax_item_invoice` FOREIGN KEY (`invoice_tax_id`) REFERENCES `invoice_tax` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_invoice_tax_item_company` FOREIGN KEY (`company_id`) REFERENCES `people` (`id`),
  CONSTRAINT `fk_invoice_tax_item_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `people` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_invoice_tax_item_product` FOREIGN KEY (`product_id`) REFERENCES `product` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS `invoice_tax_item`');
    }
}
