<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Fiscal\PurchaseInvoiceDistributionService;
use ControleOnline\Service\LoggerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(name: 'fiscal:dfe:sync', description: 'Baixa da SEFAZ (Distribuição DF-e) as NF-e emitidas contra a empresa do domínio e grava os documentos na fila de integração (api-platform-accounting#66).')]
class FiscalDfeSyncCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        private EntityManagerInterface $manager,
        private PurchaseInvoiceDistributionService $distribution,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        parent::__construct('fiscal:dfe:sync');
    }

    protected function configure(): void
    {
        $this
            ->addOption('max-batches', null, InputOption::VALUE_REQUIRED, 'Lotes de até 50 documentos por execução', '20')
            ->addOption('manifest', null, InputOption::VALUE_NONE, 'Registra Ciência da Operação nos resumos e baixa o XML completo')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só consulta: não enfileira, não grava o NSU, não manifesta')
            ->addOption('auto', null, InputOption::VALUE_NONE, 'Rotina (cron): segue as configs fiscal-dfe-auto-download/acknowledge da empresa (padrão: ligada se houver certificado)');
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
        $manifest = (bool) $this->input->getOption('manifest');
        if ($this->input->getOption('auto')) {
            // The cron runs in every tenant: companies without certificate, or with the download off, do not talk to SEFAZ.
            $mode = $this->distribution->autoMode($company);
            if ($mode === '') {
                return Command::SUCCESS;
            }
            $manifest = $mode === 'manifest';
        }
        $report = $this->distribution->sync(
            $company,
            max(1, (int) $this->input->getOption('max-batches')),
            $manifest,
            $dryRun,
        );
        $this->output->writeln(sprintf('SEFAZ: %s | lotes %d | NSU %d de %d%s', $report['status'], $report['batches'], $report['lastNsu'], $report['maxNsu'], $dryRun ? ' | DRY-RUN' : ''));
        $this->output->writeln(sprintf('NF-e de compra na fila: %d | outras (não destinatário): %d | resumos: %d | ciência: %d | baixadas após ciência: %d', count($report['queued']), $report['notRecipient'], count($report['summaries']), count($report['acknowledged']), count($report['fetched'])));
        foreach ($report['errors'] as $error) {
            $this->output->writeln('<comment>' . $error . '</comment>');
        }

        return $report['errors'] === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
