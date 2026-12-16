<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Library\NFePHP;

/**
 * Read-only diagnosis of the company's fiscal certificate (receita-federal-* configs).
 * Never returns, prints or logs the password or the private key.
 */
class CertificateCheckService extends NFePHP
{
    // DER of OID 2.16.76.1.3.3 (ICP-Brasil: CNPJ of the e-CNPJ holder).
    private const CNPJ_OID_DER = "\x06\x05\x60\x4C\x01\x03\x03";

    public function check(People $company, bool $querySefaz = true): array
    {
        // The document column is numeric: a CNPJ starting with 0 loses it, so pad back to 14 digits.
        $companyCnpj = $this->digits($company->getOneDocument()?->getDocument());
        $companyCnpj = $companyCnpj === '' ? '' : str_pad($companyCnpj, 14, '0', STR_PAD_LEFT);
        $environment = $this->configValue($company, 'receita-federal-environment') ?: '2';
        $result = [
            'company' => ['id' => $company->getId(), 'name' => $company->getName(), 'cnpj' => $companyCnpj],
            'environment' => $environment === '1' ? 'producao' : 'homologacao',
            'certificateFile' => false,
            'passwordConfigured' => false,
            'passwordOk' => false,
            'holder' => null,
            'cnpj' => null,
            'cnpjMatchesCompany' => false,
            'validFrom' => null,
            'validTo' => null,
            'expired' => null,
            'sefaz' => null,
            'errors' => [],
        ];

        $filePath = $this->configValue($company, 'receita-federal-certificate-file');
        $password = $this->configValue($company, 'receita-federal-certificate-password');
        $result['passwordConfigured'] = $password !== null && $password !== '';

        $file = $filePath ? $this->manager->getRepository(File::class)->find((int) preg_replace('/\D+/', '', $filePath)) : null;
        if (!$file) {
            $result['errors'][] = 'Arquivo do certificado (receita-federal-certificate-file) não encontrado.';
            return $result;
        }
        $content = $file->getContent(true);
        $result['certificateFile'] = $content !== '';
        if (!$result['passwordConfigured']) {
            $result['errors'][] = 'Senha do certificado (receita-federal-certificate-password) não configurada.';
            return $result;
        }

        $certPem = $this->readPublicCertificate($content, (string) $password);
        if ($certPem === null) {
            $result['errors'][] = 'A senha não abriu o certificado (ou o arquivo não é um PKCS12 válido).';
            return $result;
        }
        $result['passwordOk'] = true;

        $info = openssl_x509_parse($certPem) ?: [];
        $commonName = (string) ($info['subject']['CN'] ?? '');
        $holder = trim((string) preg_replace('/:\d{11,14}$/', '', $commonName));
        $result['holder'] = $holder !== '' ? $holder : null;
        $result['cnpj'] = $this->certificateCnpj($certPem, $commonName);
        $result['cnpjMatchesCompany'] = $result['cnpj'] !== null && $result['cnpj'] === $companyCnpj;
        if (isset($info['validFrom_time_t'], $info['validTo_time_t'])) {
            $result['validFrom'] = date(DATE_ATOM, (int) $info['validFrom_time_t']);
            $result['validTo'] = date(DATE_ATOM, (int) $info['validTo_time_t']);
            $result['expired'] = time() > (int) $info['validTo_time_t'];
        }
        if ($companyCnpj === '') {
            $result['errors'][] = 'A empresa não tem CNPJ cadastrado (documento CNPJ da pessoa jurídica).';
        } elseif (!$result['cnpjMatchesCompany']) {
            $result['errors'][] = 'O CNPJ do certificado não é o CNPJ da empresa.';
        }

        if ($querySefaz) {
            // The status query only needs a valid CNPJ in the NFePHP config: fall back to the certificate one.
            $result['sefaz'] = $this->sefazStatus($company, $content, (string) $password, $environment, $companyCnpj !== '' ? $companyCnpj : (string) $result['cnpj']);
        }

        return $result;
    }

    /** Returns only the public certificate (PEM); the private key is discarded. */
    private function readPublicCertificate(string $content, string $password): ?string
    {
        $certs = [];
        if (@openssl_pkcs12_read($content, $certs, $password) && !empty($certs['cert'])) {
            return $certs['cert'];
        }

        // Legacy (RC2/3DES) PKCS12 not supported by OpenSSL 3 defaults: extract the client cert only.
        $pfx = tempnam(sys_get_temp_dir(), 'chk-pfx-');
        $pass = tempnam(sys_get_temp_dir(), 'chk-pass-');
        if (!$pfx || !$pass) {
            return null;
        }
        try {
            chmod($pfx, 0600);
            chmod($pass, 0600);
            file_put_contents($pfx, $content);
            file_put_contents($pass, $password);
            $command = sprintf(
                '/usr/bin/openssl pkcs12 -legacy -in %s -passin file:%s -nokeys -clcerts 2>/dev/null',
                escapeshellarg($pfx),
                escapeshellarg($pass)
            );
            exec($command, $output, $status);
            if ($status !== 0) {
                return null;
            }
            preg_match('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', implode("\n", $output), $match);
            return $match[0] ?? null;
        } finally {
            @unlink($pfx);
            @unlink($pass);
        }
    }

    private function certificateCnpj(string $certPem, string $commonName): ?string
    {
        $base64 = preg_replace('/-----[^-]+-----|\s+/', '', $certPem);
        $der = base64_decode((string) $base64, true) ?: '';
        $position = strpos($der, self::CNPJ_OID_DER);
        if ($position !== false && preg_match('/\d{14}/', substr($der, $position + 7, 40), $match)) {
            return $match[0];
        }
        if (preg_match('/:(\d{14})$/', $commonName, $match)) {
            return $match[1];
        }

        return null;
    }

    private function sefazStatus(People $company, string $content, string $password, string $environment, string $cnpj): array
    {
        $address = $company->getAddress()[0] ?? null;
        $uf = $address?->getStreet()?->getDistrict()?->getCity()?->getState()?->getUf() ?: 'SP';
        try {
            $config = json_encode([
                'atualizacao' => date('Y-m-d H:i:s'),
                'tpAmb' => (int) $environment,
                'razaosocial' => (string) $company->getName(),
                'cnpj' => $cnpj,
                'siglaUF' => $uf,
                'schemes' => 'PL_009_V4',
                'versao' => '4.00',
            ]);
            $tools = new \NFePHP\NFe\Tools($config, $this->readCertificate($content, $password));
            $tools->model('55');
            $response = $tools->sefazStatus($uf, (int) $environment);
            $std = (new \NFePHP\NFe\Common\Standardize($response))->toStd();

            return [
                'uf' => $uf,
                'ok' => (string) ($std->cStat ?? '') === '107',
                'cStat' => (string) ($std->cStat ?? ''),
                'xMotivo' => (string) ($std->xMotivo ?? ''),
            ];
        } catch (\Throwable $exception) {
            return ['uf' => $uf, 'ok' => false, 'error' => $this->safeMessage($exception->getMessage(), $password)];
        }
    }

    private function safeMessage(string $message, string $password): string
    {
        return $password !== '' ? str_replace($password, '***', $message) : $message;
    }

    private function digits(?string $value): string
    {
        return (string) preg_replace('/\D+/', '', (string) $value);
    }
}
