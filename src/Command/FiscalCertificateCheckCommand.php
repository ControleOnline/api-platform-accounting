<?php

namespace ControleOnline\Command;

use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Service\CertificateCheckService;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(name: 'fiscal:certificate:check', description: 'Confere o certificado fiscal da empresa do domínio (titular, CNPJ, validade, senha e status da SEFAZ). Não exibe senha nem chave.')]
class FiscalCertificateCheckCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        private EntityManagerInterface $manager,
        private CertificateCheckService $checker,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        parent::__construct('fiscal:certificate:check');
    }

    protected function configure(): void
    {
        // --domain comes from DefaultCommand, which switches to the tenant database of that domain.
        $this
            ->addOption('no-sefaz', null, InputOption::VALUE_NONE, 'Não consultar o status do serviço na SEFAZ')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Saída em JSON');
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
        $input = $this->input;
        $output = $this->output;
        $domain = strtolower(trim((string) $input->getOption('domain')));
        $domain = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $domain);
        $domain = (string) preg_replace('#[/?\#].*$#', '', $domain);
        if ($domain === '') {
            $output->writeln('<error>Informe --domain=<host>.</error>');
            return Command::INVALID;
        }

        // Same lookup the API does for the App-Domain header (people_domain.domain).
        $peopleDomain = $this->manager->getRepository(PeopleDomain::class)->findOneBy(['domain' => $domain]);
        $company = $peopleDomain?->getPeople();
        if (!$company) {
            $output->writeln(sprintf('<error>Nenhuma empresa para o domínio "%s".</error>', $domain));
            return Command::FAILURE;
        }

        $result = $this->checker->check($company, !$input->getOption('no-sefaz'));
        if ($input->getOption('json')) {
            $output->writeln((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $yes = static fn ($value): string => $value ? 'sim' : 'não';
            $output->writeln(sprintf('Empresa: #%s %s (CNPJ %s)', $result['company']['id'], $result['company']['name'], $result['company']['cnpj'] ?: '-'));
            $output->writeln('Ambiente: ' . $result['environment']);
            $output->writeln('Arquivo do certificado: ' . $yes($result['certificateFile']));
            $output->writeln('Senha configurada: ' . $yes($result['passwordConfigured']));
            $output->writeln('Senha abriu o arquivo: ' . $yes($result['passwordOk']));
            $output->writeln('Titular: ' . ($result['holder'] ?? '-'));
            $output->writeln('CNPJ do certificado: ' . ($result['cnpj'] ?? '-'));
            $output->writeln('CNPJ bate com a empresa: ' . $yes($result['cnpjMatchesCompany']));
            $output->writeln(sprintf('Validade: %s até %s%s', $result['validFrom'] ?? '-', $result['validTo'] ?? '-', $result['expired'] ? ' (VENCIDO)' : ''));
            if (is_array($result['sefaz'])) {
                $sefaz = $result['sefaz'];
                $output->writeln(sprintf(
                    'SEFAZ %s (NFeStatusServico): %s',
                    $sefaz['uf'],
                    isset($sefaz['error']) ? 'erro: ' . $sefaz['error'] : sprintf('%s - %s', $sefaz['cStat'], $sefaz['xMotivo'])
                ));
            }
            foreach ($result['errors'] as $error) {
                $output->writeln('<comment>' . $error . '</comment>');
            }
        }

        return $result['passwordOk'] && $result['cnpjMatchesCompany'] ? Command::SUCCESS : Command::FAILURE;
    }
}
