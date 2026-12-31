<?php

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Library\NFePHP;
use ControleOnline\Service\ConfigService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Downloads every NF-e issued against the company from SEFAZ (NFeDistribuicaoDFe) and writes each document to the
 * `integration` table (api-platform-accounting#66); the queue turns them into invoice_tax, items and purchase
 * order (FiscalDocumentQueue). Uses the company's own fiscal certificate (receita-federal-* configs);
 * the NSU cursor is kept in the "receita-federal-dfe-last-nsu" config, so each run continues where the last stopped.
 */
class PurchaseInvoiceDistributionService extends NFePHP
{
    public const LAST_NSU_KEY = 'receita-federal-dfe-last-nsu';
    /** SEFAZ asks 1 h between queries once there is nothing new (137) or after "consumo indevido" (656). */
    public const NEXT_ALLOWED_KEY = 'receita-federal-dfe-next-allowed';
    private const ACKNOWLEDGE_EVENT = 210210; // Ciência da Operação

    public function __construct(
        EntityManagerInterface $manager,
        Security $security,
        KernelInterface $appKernel,
        private DistDfeResponseParser $parser,
        private FiscalDocumentQueue $queue,
        private ConfigService $configService,
    ) {
        parent::__construct($manager, $security, $appKernel);
    }

    /**
     * @return array{batches:int,queued:list<string>,summaries:list<string>,acknowledged:list<string>,fetched:list<string>,lastNsu:int,maxNsu:int,status:string,errors:list<string>}
     */
    public function sync(People $company, int $maxBatches, bool $acknowledge, bool $dryRun): array
    {
        $lastNsu = (int) ($this->configValue($company, self::LAST_NSU_KEY) ?: 0);
        $report = ['batches' => 0, 'queued' => [], 'summaries' => [], 'acknowledged' => [], 'fetched' => [], 'notRecipient' => 0, 'lastNsu' => $lastNsu, 'maxNsu' => 0, 'status' => '', 'errors' => []];
        $nextAllowed = (int) ($this->configValue($company, self::NEXT_ALLOWED_KEY) ?: 0);
        if ($nextAllowed > time()) {
            $report['status'] = 'aguardando a SEFAZ até ' . date(DATE_ATOM, $nextAllowed);

            return $report;
        }
        $tools = $this->tools($company);
        $cnpj = $this->companyCnpj($company);

        while ($report['batches'] < $maxBatches) {
            $answer = $this->parser->parse($tools->sefazDistDFe($lastNsu));
            $report['batches']++;
            $report['status'] = $answer['cStat'] . ' - ' . $answer['xMotivo'];
            $report['maxNsu'] = $answer['maxNSU'];
            if (in_array($answer['cStat'], ['137', '656'], true)) {
                // Nothing new, or "consumo indevido": wait 1 h as SEFAZ asks (not an error).
                if (!$dryRun) {
                    $this->saveConfig($company, self::NEXT_ALLOWED_KEY, (string) (time() + 3600));
                }
                break;
            }
            if ($answer['cStat'] !== '138') {
                $report['errors'][] = 'SEFAZ: ' . $report['status'];
                break;
            }
            foreach ($answer['docs'] as $doc) {
                $this->handleDocument($company, $cnpj, $doc, $dryRun, $report);
            }
            // Cursor after the page is written (never back to 0): if the writing fails, the page is read again.
            $lastNsu = max($lastNsu, $answer['ultNSU']);
            $report['lastNsu'] = $lastNsu;
            if (!$dryRun) {
                $this->saveConfig($company, self::LAST_NSU_KEY, (string) $lastNsu);
            }
            if ($lastNsu >= $answer['maxNSU']) {
                if (!$dryRun) {
                    $this->saveConfig($company, self::NEXT_ALLOWED_KEY, (string) (time() + 3600));
                }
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

    private function handleDocument(People $company, string $cnpj, array $doc, bool $dryRun, array &$report): void
    {
        $kind = DistDfeResponseParser::kind($doc['schema']);
        $key = (string) $doc['key'];
        if ($kind === 'summary' && $key !== '') {
            $report['summaries'][] = $key;
            if (!$dryRun) {
                $this->queue->addDocument($company, $kind, $key, $doc['nsu'], $doc['xml']);
            }
        }
        if ($kind !== 'nfe') {
            return;
        }
        // Only purchases: notes where the company is the recipient (not only the carrier or an authorized reader).
        if (DistDfeResponseParser::recipientCnpj($doc['xml']) !== $cnpj) {
            $report['notRecipient']++;
            return;
        }
        if ($dryRun || $this->queue->addDocument($company, $kind, $key, $doc['nsu'], $doc['xml'])) {
            $report['queued'][] = $key;
        }
    }

    private function acknowledgeAndFetch(People $company, $tools, string $key, array &$report): void
    {
        try {
            $answer = $this->parser->parse($tools->sefazManifesta($key, self::ACKNOWLEDGE_EVENT));
            // 135 = registered; 573 = already registered before: both let the full XML be downloaded.
            if (!in_array($answer['eventStatus'], ['135', '573'], true)) {
                $report['errors'][] = sprintf('%s: ciência recusada (%s)', $key, $answer['eventStatus'] ?: $answer['cStat']);
                return;
            }
            $report['acknowledged'][] = $key;
            $answer = $this->parser->parse($tools->sefazDistDFe(0, 0, $key));
            foreach ($answer['docs'] as $doc) {
                if (DistDfeResponseParser::kind($doc['schema']) === 'nfe') {
                    $this->queue->addDocument($company, 'nfe', $key, $doc['nsu'], $doc['xml']);
                    $report['fetched'][] = $key;
                }
            }
        } catch (\Throwable $error) {
            $report['errors'][] = sprintf('%s: %s', $key, $error->getMessage());
        }
    }

    private function companyCnpj(People $company): string
    {
        return str_pad((string) preg_replace('/\D+/', '', (string) $company->getOneDocument()?->getDocument()), 14, '0', STR_PAD_LEFT);
    }

    private function tools(People $company): \NFePHP\NFe\Tools
    {
        $cnpj = $this->companyCnpj($company);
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

    private function saveConfig(People $company, string $key, string $value): void
    {
        $config = $this->manager->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => $key]);
        if (!$config instanceof Config) {
            $config = (new Config())->setPeople($company)->setConfigKey($key)->setVisibility('private');
        }
        if (!$config->getModule()) {
            // config.module_id is NOT NULL: same module the CT-e/MDF-e counters use.
            $config->setModule($this->configService->discoveryModule('config'));
        }
        $config->setConfigValue($value);
        $this->manager->persist($config);
        $this->manager->flush();
    }
}
