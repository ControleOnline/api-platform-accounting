<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Fiscal\PurchaseItemService;
use ControleOnline\Service\LoggerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(name: 'fiscal:purchase-items:sync', description: 'Cria os itens das NF-e de compra já importadas e concilia com os produtos (api-platform-accounting#68).')]
class FiscalPurchaseItemsSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        private EntityManagerInterface $manager,
        private PurchaseItemService $items,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        parent::__construct('fiscal:purchase-items:sync');
    }

    protected function configure(): void
    {
        $this->addOption('key', null, InputOption::VALUE_REQUIRED, 'Só a NF-e desta chave');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '') {
            $output->writeln('<error>Informe --domain=<host>.</error>');
            return Command::INVALID;
        }
        return parent::execute($input, $output);
    }

    protected function runCommand(): int
    {
        $domain = strtolower(trim((string) $this->input->getOption('domain')));
        $company = $this->manager->getRepository(PeopleDomain::class)->findOneBy(['domain' => $domain])?->getPeople();
        if (!$company) {
            $this->output->writeln(sprintf('<error>Nenhuma empresa para o domínio "%s".</error>', $domain));
            return Command::FAILURE;
        }

        $criteria = ['company' => $company, 'client' => $company, 'invoiceModel' => 55];
        if ($key = trim((string) $this->input->getOption('key'))) {
            $criteria['invoiceKey'] = $key;
        }
        $errors = 0;
        foreach ($this->manager->getRepository(InvoiceTax::class)->findBy($criteria, ['id' => 'ASC']) as $invoice) {
            try {
                $report = $this->items->syncInvoice($invoice);
                $this->output->writeln(sprintf(
                    'NF-e %s: %d itens | conciliados %d | sugeridos %d | sem vínculo %d%s',
                    $invoice->getInvoiceKey(), $report['items'], $report['confirmed'], $report['suggested'], $report['pending'],
                    $report['order'] ? ' | pedido de compra ' . $report['order'] : ''
                ));
            } catch (\Throwable $error) {
                $errors++;
                $this->output->writeln(sprintf('<comment>NF-e %s: %s</comment>', $invoice->getInvoiceKey(), $error->getMessage()));
            }
        }

        return $errors === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
