<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Fiscal\FiscalDocumentQueue;
use ControleOnline\Service\LoggerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(name: 'fiscal:purchase-items:sync', description: 'Põe na fila os itens e a conciliação das NF-e de compra já importadas (api-platform-accounting#68).')]
class FiscalPurchaseItemsSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        private EntityManagerInterface $manager,
        private FiscalDocumentQueue $queue,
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
        $queued = 0;
        foreach ($this->manager->getRepository(InvoiceTax::class)->findBy($criteria, ['id' => 'ASC']) as $invoice) {
            $this->queue->addItems($company, $invoice);
            $queued++;
        }
        $this->output->writeln(sprintf('%d NF-e na fila %s.', $queued, FiscalDocumentQueue::ITEMS));

        return Command::SUCCESS;
    }
}
