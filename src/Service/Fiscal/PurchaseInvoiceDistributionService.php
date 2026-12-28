<?php

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Library\NFePHP;
use ControleOnline\Service\Imports\InvoiceTaxImportProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Brings every NF-e issued against the company from SEFAZ (NFeDistribuicaoDFe) into invoice_tax
 * (api-platform-accounting#66). Uses the company's own fiscal certificate (receita-federal-* configs);
 * the NSU cursor is kept in the "receita-federal-dfe-last-nsu" config, so each run continues where the last stopped.
 */
class PurchaseInvoiceDistributionService extends NFePHP
{
    public const LAST_NSU_KEY = 'receita-federal-dfe-last-nsu';
    private const ACKNOWLEDGE_EVENT = 210210; // Ciência da Operação

    public function __construct(
        EntityManagerInterface $manager,
        Security $security,
        KernelInterface $appKernel,
        private InvoiceTaxImportProcessor $importer,
        private DistDfeResponseParser $parser,
    ) {
        parent::__construct($manager, $security, $appKernel);
    }

    /**
     * @return array{batches:int,imported:list<string>,summaries:list<string>,acknowledged:list<string>,fetched:list<string>,lastNsu:int,maxNsu:int,status:string,errors:list<string>}
     */
    public function sync(People $company, int $maxBatches, bool $acknowledge, bool $dryRun): array
    {
        $tools = $this->tools($company);
        $lastNsu = (int) ($this->configValue($company, self::LAST_NSU_KEY) ?: 0);
        $report = ['batches' => 0, 'imported' => [], 'summaries' => [], 'acknowledged' => [], 'fetched' => [], 'lastNsu' => $lastNsu, 'maxNsu' => 0, 'status' => '', 'errors' => []];

        while ($report['batches'] < $maxBatches) {
            $answer = $this->parser->parse($tools->sefazDistDFe($lastNsu));
            $report['batches']++;
            $report['status'] = $answer['cStat'] . ' - ' . $answer['xMotivo'];
            $report['maxNsu'] = $answer['maxNSU'];
            if ($answer['cStat'] !== '138') {
                break; // 137 = nothing new (SEFAZ asks to wait 1 h); anything else is an error to read.
            }
            foreach ($answer['docs'] as $doc) {
                $this->handleDocument($company, $doc, $dryRun, $report);
            }
            $lastNsu = $answer['ultNSU'];
            $report['lastNsu'] = $lastNsu;
            if (!$dryRun) {
                $this->saveLastNsu($company, $lastNsu);
            }
            if ($lastNsu >= $answer['maxNSU']) {
                break;
            }
        }

        if ($acknowledge && !$dryRun) {
            foreach ($report['summaries'] as $key) {
                $this->acknowledgeAndFetch($company, $tools, $key, $report);
            }
        }

        return $report;
    }

    private function handleDocument(People $company, array $doc, bool $dryRun, array &$report): void
    {
        $kind = DistDfeResponseParser::kind($doc['schema']);
        if ($kind === 'summary' && $doc['key']) {
            $report['summaries'][] = $doc['key'];
        }
        if ($kind !== 'nfe') {
            return;
        }
        $report['imported'][] = (string) $doc['key'];
        if ($dryRun) {
            return;
        }
        try {
            $this->importer->importXmlContent($company, sprintf('nfe-%s.xml', $doc['key'] ?: $doc['nsu']), $doc['xml']);
        } catch (\Throwable $error) {
            $report['errors'][] = sprintf('%s: %s', $doc['key'] ?: $doc['nsu'], $error->getMessage());
        }
    }

    private function acknowledgeAndFetch(People $company, $tools, string $key, array &$report): void
    {
        try {
            $tools->sefazManifesta($key, self::ACKNOWLEDGE_EVENT);
            $report['acknowledged'][] = $key;
            $answer = $this->parser->parse($tools->sefazDistDFe(0, 0, $key));
            foreach ($answer['docs'] as $doc) {
                if (DistDfeResponseParser::kind($doc['schema']) === 'nfe') {
                    $this->importer->importXmlContent($company, sprintf('nfe-%s.xml', $key), $doc['xml']);
                    $report['fetched'][] = $key;
                }
            }
        } catch (\Throwable $error) {
            $report['errors'][] = sprintf('%s: %s', $key, $error->getMessage());
        }
    }

    private function tools(People $company): \NFePHP\NFe\Tools
    {
        $cnpj = str_pad((string) preg_replace('/\D+/', '', (string) $company->getOneDocument()?->getDocument()), 14, '0', STR_PAD_LEFT);
        $address = $company->getAddress()[0] ?? null;
        $uf = $address?->getStreet()?->getDistrict()?->getCity()?->getState()?->getUf() ?: 'SP';
        $filePath = $this->configValue($company, 'receita-federal-certificate-file');
        $password = $this->configValue($company, 'receita-federal-certificate-password');
        $file = $filePath ? $this->manager->getRepository(File::class)->find((int) preg_replace('/\D+/', '', $filePath)) : null;
        if (!$file || !$password) {
            throw new \RuntimeException('Certificado fiscal da empresa não configurado.');
        }
        $tools = new \NFePHP\NFe\Tools((string) json_encode([
            'atualizacao' => date('Y-m-d H:i:s'),
            'tpAmb' => (int) ($this->configValue($company, 'receita-federal-environment') ?: 2),
            'razaosocial' => (string) $company->getName(),
            'cnpj' => $cnpj,
            'siglaUF' => $uf,
            'schemes' => 'PL_009_V4',
            'versao' => '4.00',
        ]), $this->readCertificate($file->getContent(true), $password));
        $tools->model('55');

        return $tools;
    }

    private function saveLastNsu(People $company, int $nsu): void
    {
        $config = $this->manager->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => self::LAST_NSU_KEY]);
        if (!$config instanceof Config) {
            $config = (new Config())->setPeople($company)->setConfigKey(self::LAST_NSU_KEY)->setVisibility('private');
        }
        $config->setConfigValue((string) $nsu);
        $this->manager->persist($config);
        $this->manager->flush();
    }
}
