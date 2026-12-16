<?php

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\File;
use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderInvoiceTax;
use ControleOnline\Entity\People;
use ControleOnline\Library\NFePHP;
use NFePHP\NFe\Common\Standardize;
use NFePHP\NFe\Complements;
use NFePHP\NFe\Tools;

/**
 * Issues sale NF-e (model 55) for a company: emitter data from the company and its receita-federal-* configs,
 * sale data (recipient, items, freight, payments) from the caller. Signs with the company A1 certificate,
 * transmits synchronously to the SEFAZ of the emitter state and stores the authorized XML (nfeProc) in
 * invoice_tax, linked to the orders. Never logs or returns the certificate password.
 *
 * Numbering: production follows NFePHP::getLastFiscalNumber (never reuses a number of the series);
 * homologation has its own counter (receita-federal-nfe-homolog-last-number) and is not stored in invoice_tax.
 * A rejected number is given back (the SEFAZ did not use it). An attempt whose outcome is unknown (timeout)
 * keeps its number and signed XML: retry() asks the SEFAZ by the access key before sending anything again.
 */
class NFeSaleEmissionService extends NFePHP
{
    public const STATUS_AUTHORIZED = 'authorized';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_PENDING = 'pending';
    public const STATUS_ERROR = 'error';

    /** SEFAZ answers that mean "try again later" (service down, timeouts, overload). */
    private const TRANSIENT_CSTAT = ['105', '108', '109', '999'];

    private ?NFeSaleXmlBuilder $builder = null;

    public function __construct(
        \Doctrine\ORM\EntityManagerInterface $manager,
        \Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface $security,
        \Symfony\Component\HttpKernel\KernelInterface $appKernel,
        private \ControleOnline\Service\Imports\InvoiceTaxImportProcessor $importProcessor,
        private \ControleOnline\Service\FileService $fileService,
    ) {
        parent::__construct($manager, $security, $appKernel);
    }

    /** Emitter block (CNPJ, name, IE, CRT, address with IBGE code) or an exception saying what is missing. */
    public function resolveEmitter(People $company): array
    {
        $cnpj = $this->companyCnpj($company);
        if (strlen($cnpj) !== 14) {
            throw new \RuntimeException('CNPJ da empresa não cadastrado (documento CNPJ da pessoa jurídica).');
        }
        $ie = (string) preg_replace('/\D+/', '', (string) $this->configValue($company, 'receita-federal-state-registration'));
        if ($ie === '') {
            throw new \RuntimeException('Inscrição estadual não configurada (Receita Federal > Gerais).');
        }
        $address = $company->getAddress()[0] ?? null;
        if (!$address || !$address->getStreet()) {
            throw new \RuntimeException('Endereço da empresa não cadastrado.');
        }
        $street = $address->getStreet();
        $district = $street->getDistrict();
        $city = $district?->getCity();
        $uf = (string) $city?->getState()?->getUf();
        $cityName = (string) $city?->getCity();
        $phone = $company->getPhone()[0] ?? null;

        return [
            'CNPJ' => $cnpj,
            'xNome' => $this->configValue($company, 'receita-federal-company-name') ?: (string) $company->getName(),
            'xFant' => (string) ($company->getAlias() ?: $company->getName()),
            'IE' => $ie,
            'CRT' => (int) ($this->configValue($company, 'receita-federal-tax-regime') ?: 1),
            'address' => [
                'xLgr' => (string) $street->getStreet(),
                'nro' => (string) ($address->getNumber() ?: 'S/N'),
                'xCpl' => (string) $address->getComplement(),
                'xBairro' => (string) $district?->getDistrict(),
                'cMun' => $this->resolveIbgeCode($cityName, $uf),
                'xMun' => $cityName,
                'UF' => $uf,
                'CEP' => (string) $street->getCep()?->getCep(),
                'fone' => $phone ? $phone->getDdd() . $phone->getPhone() : null,
            ],
        ];
    }

    public function environment(People $company, ?string $override = null): string
    {
        $value = $override ?: ($this->configValue($company, 'receita-federal-environment') ?: '2');

        return $value === '1' ? '1' : '2';
    }

    /**
     * Emits one NF-e. $sale (see NFeSaleXmlBuilder) without tpAmb/serie/nNF, plus:
     *  - orders: list<Order> linked to the invoice (production)
     *  - reference: free text kept in the logs (e.g. "ML shipment 123")
     * $options: environment ('1'|'2'), onSigned(callable(array $attempt)) to persist the attempt before sending.
     *
     * @return array{status: string, cStat: ?string, xMotivo: ?string, key: ?string, number: ?int, serie: ?string,
     *               environment: string, protocol: ?string, invoice_tax_id: ?int, xml_file_id: ?int, xml?: string}
     */
    public function emit(People $company, array $sale, array $options = []): array
    {
        $environment = $this->environment($company, $options['environment'] ?? null);
        $serie = (string) ($this->configValue($company, 'receita-federal-nfe-serie') ?: '1');
        $emitter = $this->resolveEmitter($company);
        $sale['dest']['address']['cMun'] = $sale['dest']['address']['cMun']
            ?? $this->resolveIbgeCode((string) $sale['dest']['address']['xMun'], (string) $sale['dest']['address']['UF']);

        $this->model = '55';
        $this->version = NFeSaleXmlBuilder::VERSION;
        $number = $this->reserveNumber($company, $environment, $serie);

        $sale['tpAmb'] = (int) $environment;
        $sale['serie'] = $serie;
        $sale['nNF'] = $number;
        $sale['respTec'] ??= [
            'CNPJ' => preg_replace('/\D+/', '', (string) ($this->configValue($company, 'receita-federal-nfe-responsavel-cnpj') ?: $emitter['CNPJ'])),
            'xContato' => $this->configValue($company, 'receita-federal-nfe-responsavel-contato') ?: 'Controle Online',
            'email' => $this->configValue($company, 'receita-federal-nfe-responsavel-email') ?: 'suporte@controleonline.com',
            'fone' => $this->configValue($company, 'receita-federal-nfe-responsavel-fone') ?: ($emitter['address']['fone'] ?: '11999999999'),
        ];

        try {
            $built = $this->builder()->build($emitter, $sale);
            if ($built['errors'] !== [] || trim($built['xml']) === '') {
                $this->releaseNumber($company, $environment, $number);
                return $this->result(self::STATUS_ERROR, null, 'XML inválido: ' . implode('; ', $built['errors']), null, $number, $serie, $environment);
            }

            $tools = $this->tools($company, $environment, $emitter);
            $signed = $tools->signNFe($built['xml']);
        } catch (\Throwable $exception) {
            $this->releaseNumber($company, $environment, $number);
            return $this->result(self::STATUS_ERROR, null, $this->safe($company, $exception->getMessage()), null, $number, $serie, $environment);
        }

        $key = $this->extractKey($signed) ?? $built['key'];
        $attempt = ['key' => $key, 'number' => $number, 'serie' => $serie, 'environment' => $environment, 'signed_xml' => $signed];
        if (isset($options['onSigned']) && is_callable($options['onSigned'])) {
            ($options['onSigned'])($attempt);
        }

        return $this->transmit($company, $tools, $signed, $attempt, $sale['orders'] ?? []);
    }

    /**
     * Resolves an attempt whose outcome is unknown: asks the SEFAZ by key; authorized → stores it, not found →
     * sends the same signed XML again (same key, no new number).
     */
    public function retry(People $company, array $attempt, array $orders = []): array
    {
        $environment = (string) $attempt['environment'];
        $this->model = '55';
        $this->version = NFeSaleXmlBuilder::VERSION;
        try {
            $tools = $this->tools($company, $environment, $this->resolveEmitter($company));
            $std = (new Standardize($tools->sefazConsultaChave((string) $attempt['key'], (int) $environment)))->toStd();
        } catch (\Throwable $exception) {
            return $this->result(self::STATUS_PENDING, null, $this->safe($company, $exception->getMessage()), $attempt['key'], (int) $attempt['number'], (string) $attempt['serie'], $environment);
        }

        $cStat = (string) ($std->cStat ?? '');
        if (in_array($cStat, ['100', '150'], true) && isset($std->protNFe)) {
            $protocol = $this->protocolXml($tools->lastResponse ?? '');
            $nfeProc = $protocol !== null ? $this->attachProtocol((string) $attempt['signed_xml'], $protocol) : null;
            if ($nfeProc !== null) {
                return $this->authorized($company, $nfeProc, (string) $std->protNFe->infProt->nProt, $attempt, $orders, $cStat, (string) $std->xMotivo);
            }
        }
        if ($cStat === '217') {
            return $this->transmit($company, $tools, (string) $attempt['signed_xml'], $attempt, $orders);
        }

        return $this->result(self::STATUS_PENDING, $cStat, (string) ($std->xMotivo ?? ''), $attempt['key'], (int) $attempt['number'], (string) $attempt['serie'], $environment);
    }

    /** Cancels an authorized NF-e (event 110111, within the legal deadline). */
    public function cancel(People $company, string $key, string $protocol, string $justification, string $environment): array
    {
        $this->model = '55';
        $this->version = NFeSaleXmlBuilder::VERSION;
        try {
            $tools = $this->tools($company, $environment, $this->resolveEmitter($company));
            $response = $tools->sefazCancela($key, mb_substr(str_pad($justification, 15, '.'), 0, 255), $protocol);
            $std = (new Standardize($response))->toStd();
            $event = $std->retEvento->infEvento ?? null;
            $cStat = (string) ($event->cStat ?? $std->cStat ?? '');
            $ok = in_array($cStat, ['135', '155'], true);
            if ($ok && $environment === '1') {
                $invoice = $this->manager->getRepository(InvoiceTax::class)->findOneBy(['invoiceKey' => $key]);
                if ($invoice instanceof InvoiceTax) {
                    $invoice->setFiscalAuthorizationStatus('101');
                    $this->manager->persist($invoice);
                    $this->manager->flush();
                }
            }

            return [
                'status' => $ok ? 'cancelled' : self::STATUS_REJECTED,
                'cStat' => $cStat,
                'xMotivo' => (string) ($event->xMotivo ?? $std->xMotivo ?? ''),
                'protocol' => (string) ($event->nProt ?? ''),
            ];
        } catch (\Throwable $exception) {
            return ['status' => self::STATUS_ERROR, 'cStat' => null, 'xMotivo' => $this->safe($company, $exception->getMessage()), 'protocol' => null];
        }
    }

    private function transmit(People $company, Tools $tools, string $signed, array $attempt, array $orders): array
    {
        $environment = (string) $attempt['environment'];
        $number = (int) $attempt['number'];
        $serie = (string) $attempt['serie'];
        $key = (string) $attempt['key'];

        try {
            $lote = substr(str_replace('.', '', (string) microtime(true)) . '000000000000000', 0, 15);
            $response = $tools->sefazEnviaLote([$signed], $lote, 1);
            $std = (new Standardize($response))->toStd();
            $cStat = (string) ($std->cStat ?? '');

            if ($cStat === '103' && !empty($std->infRec->nRec)) {
                for ($try = 0; $try < 4; $try++) {
                    sleep(2);
                    $response = $tools->sefazConsultaRecibo((string) $std->infRec->nRec, (int) $environment);
                    $std = (new Standardize($response))->toStd();
                    if ((string) ($std->cStat ?? '') !== '105') {
                        break;
                    }
                }
                $cStat = (string) ($std->cStat ?? '');
            }

            if (!in_array($cStat, ['104', '103', '105'], true)) {
                // Lot rejected as a whole (schema, certificate, emitter...): nothing was authorized.
                if (in_array($cStat, self::TRANSIENT_CSTAT, true)) {
                    return $this->result(self::STATUS_PENDING, $cStat, (string) ($std->xMotivo ?? ''), $key, $number, $serie, $environment);
                }
                $this->releaseNumber($company, $environment, $number);
                return $this->result(self::STATUS_REJECTED, $cStat, (string) ($std->xMotivo ?? ''), $key, $number, $serie, $environment);
            }
            if ($cStat === '105' || !isset($std->protNFe->infProt)) {
                return $this->result(self::STATUS_PENDING, $cStat, (string) ($std->xMotivo ?? 'Lote em processamento'), $key, $number, $serie, $environment);
            }

            $prot = $std->protNFe->infProt;
            $protStat = (string) ($prot->cStat ?? '');
            if (in_array($protStat, ['100', '150'], true)) {
                $nfeProc = Complements::toAuthorize($signed, $response);
                return $this->authorized($company, $nfeProc, (string) $prot->nProt, $attempt, $orders, $protStat, (string) $prot->xMotivo);
            }
            if ($protStat === '204') {
                // Same key already authorized (an earlier send went through): fetch it by key.
                return $this->retry($company, $attempt, $orders);
            }
            if ($protStat !== '539') {
                // 539 = number already used by another key: keep it reserved, the next attempt takes the next one.
                $this->releaseNumber($company, $environment, $number);
            }

            return $this->result(self::STATUS_REJECTED, $protStat, (string) ($prot->xMotivo ?? ''), $key, $number, $serie, $environment);
        } catch (\Throwable $exception) {
            // Timeout or connection error: the SEFAZ may have authorized it. Keep the number; retry() asks by key.
            return $this->result(self::STATUS_PENDING, null, $this->safe($company, $exception->getMessage()), $key, $number, $serie, $environment);
        }
    }

    /** @param list<Order> $orders */
    private function authorized(People $company, string $nfeProc, string $protocol, array $attempt, array $orders, string $cStat, string $xMotivo): array
    {
        $environment = (string) $attempt['environment'];
        $number = (int) $attempt['number'];
        $serie = (string) $attempt['serie'];
        $key = (string) $attempt['key'];
        $invoiceTaxId = null;
        $fileId = null;
        $filename = sprintf('nfe-%s-%s.xml', $key, $environment === '1' ? 'producao' : 'homologacao');

        if ($environment === '1') {
            $invoiceTax = $this->importProcessor->importXmlContent($company, $filename, $nfeProc);
            if ($invoiceTax instanceof InvoiceTax) {
                $invoiceTaxId = (int) $invoiceTax->getId();
                $fileId = $invoiceTax->getFile()?->getId();
                foreach ($orders as $order) {
                    if (!$order instanceof Order) {
                        continue;
                    }
                    $link = $this->manager->getRepository(OrderInvoiceTax::class)->findOneBy(['order' => $order, 'invoiceType' => 55, 'issuer' => $company]);
                    if (!$link instanceof OrderInvoiceTax) {
                        $link = new OrderInvoiceTax();
                        $link->setOrder($order);
                        $link->setInvoiceType(55);
                        $link->setIssuer($company);
                    }
                    $link->setInvoiceTax($invoiceTax);
                    $this->manager->persist($link);
                }
                $this->manager->flush();
            }
        } else {
            $file = $this->fileService->addFile($company, $nfeProc, 'invoice_tax', $filename, 'application', 'xml', false);
            $fileId = $file instanceof File ? $file->getId() : null;
        }

        $result = $this->result(self::STATUS_AUTHORIZED, $cStat, $xMotivo, $key, $number, $serie, $environment);
        $result['protocol'] = $protocol;
        $result['invoice_tax_id'] = $invoiceTaxId;
        $result['xml_file_id'] = $fileId;
        $result['xml'] = $nfeProc;

        return $result;
    }

    private function reserveNumber(People $company, string $environment, string $serie): int
    {
        $connection = $this->manager->getConnection();
        $connection->executeStatement('SELECT GET_LOCK(?, 30)', ['nfe-number-' . $company->getId()]);
        try {
            if ($environment === '1') {
                $number = (int) $this->getLastFiscalNumber($company);
                $this->storeCounter($company, 'receita-federal-nfe-last-number', $number);
            } else {
                $number = ((int) ($this->configValue($company, 'receita-federal-nfe-homolog-last-number') ?: 0)) + 1;
                $this->storeCounter($company, 'receita-federal-nfe-homolog-last-number', $number);
            }

            return $number;
        } finally {
            $connection->executeStatement('SELECT RELEASE_LOCK(?)', ['nfe-number-' . $company->getId()]);
        }
    }

    /** Gives a number back when the SEFAZ did not use it (rejection) and nothing was reserved after it. */
    private function releaseNumber(People $company, string $environment, int $number): void
    {
        $key = $environment === '1' ? 'receita-federal-nfe-last-number' : 'receita-federal-nfe-homolog-last-number';
        $config = $this->manager->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => $key]);
        if ($config instanceof Config && (int) $config->getConfigValue() === $number) {
            $config->setConfigValue((string) max(0, $number - 1));
            $this->manager->persist($config);
            $this->manager->flush();
        }
    }

    private function storeCounter(People $company, string $key, int $number): void
    {
        $config = $this->manager->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => $key]);
        if (!$config instanceof Config) {
            $sibling = $this->manager->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => 'receita-federal-nfe-serie'])
                ?? $this->manager->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => 'receita-federal-environment']);
            $config = new Config();
            $config->setPeople($company);
            $config->setConfigKey($key);
            $config->setVisibility('private');
            if ($sibling instanceof Config) {
                $config->setModule($sibling->getModule());
                $config->setContext($sibling->getContext());
            }
        }
        if ((int) ($config->getConfigValue() ?: 0) < $number) {
            $config->setConfigValue((string) $number);
        }
        $this->manager->persist($config);
        $this->manager->flush();
    }

    private function tools(People $company, string $environment, array $emitter): Tools
    {
        $config = json_encode([
            'atualizacao' => date('Y-m-d H:i:s'),
            'tpAmb' => (int) $environment,
            'razaosocial' => (string) $emitter['xNome'],
            'cnpj' => (string) $emitter['CNPJ'],
            'siglaUF' => (string) $emitter['address']['UF'],
            'schemes' => NFeSaleXmlBuilder::SCHEMA,
            'versao' => NFeSaleXmlBuilder::VERSION,
        ]);
        $tools = new Tools((string) $config, $this->companyCertificate($company));
        $tools->model('55');

        return $tools;
    }

    private function companyCertificate(People $company): \NFePHP\Common\Certificate
    {
        $filePath = $this->configValue($company, 'receita-federal-certificate-file');
        $password = $this->configValue($company, 'receita-federal-certificate-password');
        if (!$filePath || $password === null || $password === '') {
            throw new \RuntimeException('Certificado fiscal e senha são obrigatórios (Integrações > Receita Federal).');
        }
        $file = $this->manager->getRepository(File::class)->find((int) preg_replace('/\D+/', '', $filePath));
        if (!$file instanceof File) {
            throw new \RuntimeException('Arquivo do certificado não encontrado.');
        }

        return $this->readCertificate($file->getContent(true), $password);
    }

    /** CNPJ of the company (digits, 14 positions: the document column is numeric and drops leading zeros). */
    public function companyCnpj(People $company): string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $company->getOneDocument()?->getDocument());

        return $digits === '' ? '' : str_pad($digits, 14, '0', STR_PAD_LEFT);
    }

    /** IBGE code of a city: the city table first, then the IBGE public list of the state (no personal data sent). */
    public function resolveIbgeCode(string $city, string $uf): string
    {
        $city = trim($city);
        $uf = strtoupper(trim($uf));
        if ($city === '' || $uf === '') {
            throw new \RuntimeException('Município ou UF não informados.');
        }
        try {
            return $this->getCodMunicipio($city, $uf);
        } catch (\Throwable) {
        }

        static $cache = [];
        if (!isset($cache[$uf])) {
            $json = @file_get_contents('https://servicodados.ibge.gov.br/api/v1/localidades/estados/' . rawurlencode($uf) . '/municipios', false, stream_context_create(['http' => ['timeout' => 10]]));
            $cache[$uf] = is_string($json) ? (json_decode($json, true) ?: []) : [];
        }
        $wanted = self::normalizeName($city);
        foreach ($cache[$uf] as $row) {
            if (self::normalizeName((string) ($row['nome'] ?? '')) === $wanted) {
                return (string) $row['id'];
            }
        }

        throw new \RuntimeException(sprintf('Município %s/%s sem código IBGE.', $city, $uf));
    }

    private static function normalizeName(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $value = is_string($ascii) ? $ascii : $value;

        return (string) preg_replace('/[^a-z0-9]+/', '', str_replace(["d'", "'"], ['d', ''], $value));
    }

    private function extractKey(string $xml): ?string
    {
        return preg_match('/Id="NFe(\d{44})"/', $xml, $match) ? $match[1] : null;
    }

    private function protocolXml(string $response): ?string
    {
        return preg_match('/<protNFe[\s\S]*?<\/protNFe>/', $response, $match) ? $match[0] : null;
    }

    private function attachProtocol(string $signed, string $protNFe): ?string
    {
        $nfe = preg_replace('/^<\?xml[^>]*>\s*/', '', trim($signed));
        if (!is_string($nfe) || $nfe === '') {
            return null;
        }

        return '<?xml version="1.0" encoding="UTF-8"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            . $nfe . $protNFe . '</nfeProc>';
    }

    private function builder(): NFeSaleXmlBuilder
    {
        return $this->builder ??= new NFeSaleXmlBuilder();
    }

    private function safe(People $company, string $message): string
    {
        $password = (string) $this->configValue($company, 'receita-federal-certificate-password');

        return $password !== '' ? str_replace($password, '***', $message) : $message;
    }

    private function result(string $status, ?string $cStat, ?string $xMotivo, ?string $key, ?int $number, ?string $serie, string $environment): array
    {
        return [
            'status' => $status,
            'cStat' => $cStat,
            'xMotivo' => $xMotivo,
            'key' => $key,
            'number' => $number,
            'serie' => $serie,
            'environment' => $environment,
            'protocol' => null,
            'invoice_tax_id' => null,
            'xml_file_id' => null,
        ];
    }
}
