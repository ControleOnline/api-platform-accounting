<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Fiscal\PurchaseInvoiceFixService;
use ControleOnline\Service\LoggerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(name: 'fiscal:purchase-invoices:fix', description: 'Corrige as NF-e de compra já importadas a partir do XML: status e fornecedor do pedido, cadastro do emitente/transportadora, dados da nota e contas a pagar (api-platform-accounting#68).')]
class FiscalPurchaseInvoicesFixCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        private EntityManagerInterface $manager,
        private PurchaseInvoiceFixService $fixer,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        parent::__construct('fiscal:purchase-invoices:fix');
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só conta o que seria corrigido, sem gravar')
            ->addOption('no-payables', null, InputOption::VALUE_NONE, 'Não cria contas a pagar das duplicatas')
            ->addOption('key', null, InputOption::VALUE_REQUIRED, 'Só a NF-e desta chave');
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

        $dryRun = (bool) $this->input->getOption('dry-run');
        $criteria = ['company' => $company, 'invoiceModel' => 55];
        if ($key = trim((string) $this->input->getOption('key'))) {
            $criteria['invoiceKey'] = $key;
        }
        $totals = array_fill_keys([
            'purchases', 'not_purchase', 'unreadable', 'without_order', 'order_status_fixed', 'order_parties_fixed',
            'invoice_parties_fixed', 'people_created', 'registration_fields', 'extra_data_added', 'payables_created', 'errors',
        ], 0);
        foreach ($this->manager->getRepository(InvoiceTax::class)->findBy($criteria, ['id' => 'ASC']) as $invoice) {
            try {
                foreach ($this->fixer->fix($invoice, $company, $dryRun, !$this->input->getOption('no-payables')) as $name => $count) {
                    $totals[$name] += $count;
                }
            } catch (\Throwable $exception) {
                $totals['errors']++;
                // The message may carry data of the note: only the id and the error type go to the output.
                $this->output->writeln(sprintf('<comment>invoice_tax %d: %s</comment>', $invoice->getId(), $exception::class));
                if (!$this->manager->isOpen()) {
                    break;
                }
            }
        }

        foreach ($totals as $name => $count) {
            $this->output->writeln(sprintf('%s: %d', $name, $count));
        }
        if ($dryRun) {
            $this->output->writeln('DRY-RUN: nada foi gravado.');
        }

        return $totals['errors'] === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
