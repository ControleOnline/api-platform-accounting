<?php

namespace ControleOnline\Library;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\File;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\SalesInvoiceTax;
use ControleOnline\Entity\OrderInvoiceTax;
use Doctrine\ORM\EntityManagerInterface;
use NFePHP\Common\Certificate;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface
 AS Security;
use NFePHP\CTe\Common\Standardize;
use Symfony\Component\HttpKernel\KernelInterface;

class NFePHP
{
    protected $make;
    protected $model;
    protected $tools;
    protected $version;

    public function __construct(
        protected EntityManagerInterface $manager,
        protected Security $security,
        protected KernelInterface $appKernel
    ) {}

    //ide OBRIGATÓRIA
    protected function makeIde(Order $order)
    {
        $provider = $order->getProvider();
        $document = $provider->getOneDocument();
        //$dhEmi = date("Y-m-d\TH:i:s-03:00"); Para obter a data com diferença de fuso usar 'P'
        $dhEmi = date("Y-m-d\TH:i:sP");

        $providerAddress = $provider->getAddress()[0] ?? null;
        if (!$providerAddress) throw new \RuntimeException('Endereço do emitente não cadastrado.');
        $cityEntity = $providerAddress->getStreet()->getDistrict()->getCity();
        $stateEntity = $cityEntity->getState();
        $city = $cityEntity->getCity();
        $uf = $stateEntity->getUf();
        $stateCode = (string) $stateEntity->getIbge();
        $numeroCTE = $this->getLastFiscalNumber($provider);

        // CUIDADO: Observe que mesmo os parâmetros fixados abaixo devem ser preenchidos conforme os dados do CT-e, estude a composição da CHAVE para saber o que vai em cada campo
        $chave = $this->montaChave(
            $stateCode,
            date('y', strtotime($dhEmi)),
            date('m', strtotime($dhEmi)),
            $document->getDOcument(),
            $this->tools->model(),
            $this->configValue($provider, $this->model === '65' ? 'receita-federal-nfce-serie' : 'receita-federal-nfe-serie') ?: '1',
            $numeroCTE,
            '1',
            '10'
        );

        $cDV = substr($chave, -1);      //Digito Verificador

        /**
         * @todo
         */
        $ide = new \stdClass();
        $ide->cUF = $stateCode; // Codigo da UF da tabela do IBGE
        $ide->cCT = '99999999'; // Codigo numerico que compoe a chave de acesso
        $ide->CFOP = '6932'; // Codigo fiscal de operacoes e prestacoes
        $ide->natOp = 'PRESTACAO DE SERVICO DE TRANSPORTE A ESTABELECIMENTO FORA DO ESTADO DE ORIGEM'; // Natureza da operacao

        /**
         * @todo
         */

        //$ide->forPag = '';              // 0-Pago; 1-A pagar; 2-Outros
        $ide->mod = (string) $this->model;
        $ide->serie = $this->configValue($provider, $this->model === '65' ? 'receita-federal-nfce-serie' : 'receita-federal-nfe-serie') ?: '1';
        if ($this->model === '57') {
            $ide->nCT = $numeroCTE;
        } else {
            $ide->nNF = $numeroCTE;
        }
        $ide->dhEmi = $dhEmi; // Data e hora de emissão do CT-e: Formato AAAA-MM-DDTHH:MM:DD
        $ide->tpImp = '1'; // Formato de impressao do DACTE: 1-Retrato; 2-Paisagem.
        $ide->tpEmis = '1'; // Forma de emissao do CTe: 1-Normal; 4-EPEC pela SVC; 5-Contingência
        $ide->cDV = $cDV; // Codigo verificador
        $ide->tpAmb = $this->configValue($provider, 'receita-federal-environment') ?: '2';
        $ide->tpCTe = '0'; // 0- CT-e Normal; 1 - CT-e de Complemento de Valores;
        // 2 -CT-e de Anulação; 3 - CT-e Substituto
        $ide->procEmi = '0'; // Descricao no comentario acima
        $ide->verProc = $this->version; // versao do aplicativo emissor
        $ide->indGlobalizado = '';
        //$ide->refCTE = '';             // Chave de acesso do CT-e referenciado            
        $ide->xMunEnv = $city;
        $ide->UFEnv = $uf;
        $ide->modal = '01'; // Preencher com:01-Rodoviário; 02-Aéreo; 03-Aquaviário;04-
        $ide->tpServ = '0'; // 0- Normal; 1- Subcontratação; 2- Redespacho;
        $ide->cMunEnv = $this->getCodMunicipio($ide->xMunEnv, $ide->UFEnv); // Código do município (utilizar a tabela do IBGE)


        /**
         * @todo
         */
        // 3- Redespacho Intermediário; 4- Serviço Vinculado a Multimodal            
        $ide->xMunIni = $city;
        $ide->UFIni = $uf;
        $ide->cMunFim = '3523909'; // Utilizar a tabela do IBGE. Informar 9999999 para operações com o exterior.
        $ide->cMunFim = $this->getCodMunicipio($ide->xMunIni, $ide->UFIni); // Código do município (utilizar a tabela do IBGE)


        /**
         * @todo
         */
        $ide->xMunFim = $city;
        $ide->UFFim = $uf;
        $ide->cMunIni = $this->getCodMunicipio($ide->xMunFim, $ide->UFFim); // Código do município (utilizar a tabela do IBGE)

        $ide->retira = '1'; // Indicador se o Recebedor retira no Aeroporto; Filial,
        // Porto ou Estação de Destino? 0-sim; 1-não
        $ide->xDetRetira = ''; // Detalhes do retira
        $ide->indIEToma = '1';
        $ide->dhCont = ''; // Data e Hora da entrada em contingência; no formato AAAAMM-DDTHH:MM:SS
        $ide->xJust = '';                 // Justificativa da entrada em contingência

        $this->make->tagide($ide);
    }


    //toma OBRIGATÓRIA
    protected function makeTomador(Order $order)
    {



        // Indica o "papel" do tomador: 0-Remetente; 1-Expedidor; 2-Recebedor; 3-Destinatário
        $toma3 = new \stdClass();
        $toma3->toma = '3';
        $this->make->tagtoma3($toma3);
        //
        //$toma4 = new stdClass();
        //$toma4->toma = '4'; // 4-Outros; informar os dados cadastrais do tomador quando ele for outros
        //$toma4->CNPJ = '11509962000197'; // CNPJ
        //$toma4->CPF = ''; // CPF
        //$toma4->IE = 'ISENTO'; // Iscricao estadual
        //$toma4->xNome = 'RAZAO SOCIAL'; // Razao social ou Nome
        //$toma4->xFant = 'NOME FANTASIA'; // Nome fantasia
        //$toma4->fone = '5532128202'; // Telefone
        //$toma4->email = 'email@gmail.com';   // email
        //$cte->tagtoma4($toma4);

        //endertoma OBRIGATÓRIA
        $this->makeTomadorAddress($order);
    }

    protected function makeTomadorAddress(Order $order)
    {

        /**
         * @todo
         */
        $enderToma = new \stdClass();
        $enderToma->xLgr = 'Avenida Independência'; // Logradouro
        $enderToma->nro = '482'; // Numero
        $enderToma->xCpl = ''; // COmplemento
        $enderToma->xBairro = 'Centro'; // Bairro
        $enderToma->cMun = '4308607'; // Codigo do municipio do IBEGE Informar 9999999 para operações com o exterior
        $enderToma->xMun = 'Garibaldi'; // Nome do município (Informar EXTERIOR para operações com o exterior.
        $enderToma->CEP = '95720000'; // CEP
        $enderToma->UF = 'SP'; //$arr['siglaUF']; // Sigla UF (Informar EX para operações com o exterior.)
        $enderToma->cPais = '1058'; // Codigo do país ( Utilizar a tabela do BACEN )
        $enderToma->xPais = 'Brasil';                   // Nome do pais
        $this->make->tagenderToma($enderToma);
    }

    //emit OBRIGATÓRIA
    protected function makeEmit(Order $order)
    {
        $provider = $order->getProvider();
        $document = $provider->getOneDocument();
        $stateRegistration = $this->configValue($provider, 'receita-federal-state-registration');
        $taxRegime = (int) ($this->configValue($provider, 'receita-federal-tax-regime') ?: 1);

        $std = new \stdClass();
        $std->IE = $stateRegistration ?: null;
        $std->IEST = null;
        $std->CRT = $taxRegime;
        $std->CNPJ = $document?->getDocument();
        if (!$std->CNPJ) {
            throw new \RuntimeException('CNPJ do emitente não cadastrado.');
        }

        $emit = new \stdClass();
        $emit->CNPJ = $document->getDOcument(); // CNPJ do emitente
        //$emit->IE = '0100072968'; // Inscricao estadual
        //$emit->IEST = ""; // Inscricao estadual
        $emit->xNome = $provider->getName(); // Razao social
        $emit->xFant = $provider->getAlias(); // Nome fantasia

        $this->make->tagemit($std);

        //enderEmit OBRIGATÓRIA
        $this->makeEmitAddress($order);
    }

    protected function makeEmitAddress(Order $order)
    {
        $provider = $order->getProvider();
        /**
         * @var \ControleOnline\Entity\Address $providerAddress
         */
        $providerAddress = $provider->getAddress()[0];

        $enderEmit = new \stdClass();
        $enderEmit->xLgr = $providerAddress->getStreet()->getStreet(); // Logradouro
        $enderEmit->nro = $providerAddress->getNumber(); // Numero
        $enderEmit->xCpl = $providerAddress->getComplement(); // Complemento
        $enderEmit->xBairro = $providerAddress->getStreet()->getDistrict()->getDistrict(); // Bairro
        $enderEmit->xMun = $providerAddress->getStreet()->getDistrict()->getCity()->getCity(); // Nome do municipio            
        $enderEmit->CEP = $providerAddress->getStreet()->getCep()->getCep(); // CEP
        $enderEmit->UF =  $providerAddress->getStreet()->getDistrict()->getCity()->getState()->getUf(); // Sigla UF
        $enderEmit->cMun = $this->getCodMunicipio($enderEmit->xMun, $enderEmit->UF); // Código do município (utilizar a tabela do IBGE)
        $phone = $provider->getPhone()[0] ?? null;
        if ($phone) {
            $enderEmit->fone = $phone->getDdd() . $phone->getPhone(); // Fone
        }
        $this->make->tagenderemit($enderEmit);
    }
    //dest OPCIONAL
    protected function makeDest(Order $order)
    {
        $std = new \stdClass();
        $std->xNome = 'Eu Ltda';
        $std->CNPJ = '01234123456789';
        //$std->CPF = '12345678901';
        //$std->idEstrangeiro = 'AB1234';
        $std->indIEDest = 9;
        //$std->IE = '';
        //$std->ISUF = '12345679';
        //$std->IM = 'XYZ6543212';
        $std->email = 'seila@seila.com.br';
        $dest = $this->make->tagdest($std);


        $this->makeDestAddress($order);
    }
    //enderDest OPCIONAL
    protected function makeDestAddress(Order $order)
    {

        $std = new \stdClass();
        $std->xLgr = 'Avenida Sebastião Diniz';
        $std->nro = '458';
        $std->xCpl = null;
        $std->xBairro = 'CENTRO';
        $std->cMun = 1400100;
        $std->xMun = 'Boa Vista';
        $std->UF = 'RR';
        $std->CEP = '69301088';
        $std->cPais = 1058;
        $std->xPais = 'Brasil';
        $std->fone = '1111111111';
        $this->make->tagenderdest($std);
    }

    //prod OBRIGATÓRIA
    protected function makeProds(array|Order $orders)
    {
        $orders = $orders instanceof Order ? [$orders] : $orders;
        $item = 1;
        foreach ($orders as $order) {
            foreach ($order->getOrderProducts() as $orderProduct) {
                $product = $orderProduct->getProduct();
                if (!$product instanceof Product) {
                    continue;
                }
                $quantity = (float) $orderProduct->getQuantity();
                $total = (float) $orderProduct->getTotal();
                if ($total <= 0) {
                    $total = $quantity * (float) $orderProduct->getPrice();
                }
                $unitPrice = $quantity > 0 ? $total / $quantity : (float) $orderProduct->getPrice();
                $unit = 'UN';
                try {
                    $unit = $product->getProductUnit()?->getProductUnit() ?: 'UN';
                } catch (\Throwable) {
                    $unit = 'UN';
                }

                $std = new \stdClass();
                $std->item = $item;
                $std->cProd = $product->getSku() ?: (string) $product->getId();
                $std->cEAN = 'SEM GTIN';
                $std->cEANTrib = 'SEM GTIN';
                $std->xProd = $product->getProduct() ?: $product->getDescription();
                $std->NCM = '96081000';
                $std->CFOP = '5933';
                $std->uCom = $unit;
                $std->uTrib = $unit;
                $std->cBarra = null;
                $std->cBarraTrib = null;
                $std->qCom = $quantity;
                $std->qTrib = $quantity;
                $std->vUnCom = round($unitPrice, 2);
                $std->vUnTrib = round($unitPrice, 2);
                $std->vProd = round($total, 2);
                $std->vDesc = null;
                $std->vOutro = null;
                $std->vSeg = null;
                $std->vFrete = null;
                $std->cBenef = null;
                $std->xPed = (string) $order->getId();
                $std->nItemPed = $item;
                $std->indTot = 1;
                $this->make->tagprod($std);
                $this->makeImpostos($product, $item);
                $item++;
            }
        }
    }
    protected function makeImpostos(Product $product, $item)
    {
        $this->makePIS($product, $item);
        $this->makeCOFINS($product, $item);
        $this->makeISSQN($product, $item);

        //Imposto
        $std = new \stdClass();
        $std->item = $item; //item da NFe
        $std->vTotTrib = 0;
        $this->make->tagimposto($std);



        $std = new \stdClass();
        $this->make->tagICMSTot($std);

        $std = new \stdClass();
        $std->dCompet = '2010-09-12';
        $std->cRegTrib = 6;
        $this->make->tagISSQNTot($std);
        $this->make->tagISSQNTot($std);
    }

    protected function makeInfNFe($version)
    {
        //infNFe OBRIGATÓRIA
        $std = new \stdClass();
        $std->Id = '';
        $std->versao =  $version;
        $this->make->taginfNFe($std);
    }

    protected function makeISSQN(Product $product, $item)
    {
        // Monta a tag de impostos mas não adiciona no xml
        $std = new \stdClass();
        $std->item = $item; //item da NFe
        $std->vBC = 2.0;
        $std->vAliq = 8.0;
        $std->vISSQN = 0.16;
        $std->cMunFG = 1300029;
        $std->cMun = 1300029;
        $std->cPais = '1058';
        $std->cListServ = '01.01';
        $std->indISS = 1;
        $std->indIncentivo = 2;
        // Adiciona a tag de imposto ISSQN no xml
        $this->make->tagISSQN($std);
    }

    protected function makePIS(Product $product, $item)
    {
        //PIS
        $std = new \stdClass();
        $std->item = $item; //item da NFe
        $std->CST = '99';
        $std->vBC = 200;
        $std->pPIS = 0.65;
        $std->vPIS = 13;
        $this->make->tagPIS($std);
    }
    protected function makeCOFINS(Product $product, $item)
    {
        //COFINS
        $std = new \stdClass();
        $std->item = $item; //item da NFe
        $std->CST = '99';
        $std->vBC = 200;
        $std->pCOFINS = 3;
        $std->vCOFINS = 60;
        $this->make->tagCOFINS($std);
    }

    protected function sign(Order $order)
    {
        $this->tools->model($this->model);
        //$tools->disableCertValidation(true); //tem que desabilitar
        return $this->tools->signNFe($this->make->getXML());
    }

    protected function getCertificate(Order $order)
    {
        $provider = $order->getProvider();

        $certPath = $this->configValue($provider, 'receita-federal-certificate-file');
        $certPassword = $this->configValue($provider, 'receita-federal-certificate-password');
        if (!$certPath || !$certPassword) {
            throw new \Exception('Certificado fiscal e senha são obrigatórios.', 1);
        }

        if (! $certPath)
            throw new \Exception("Key cert path is invalid: " . $certPath, 1);
        $certContent = $this->manager->getRepository(File::class)->find((int) preg_replace('/\D+/', '', $certPath));
        if (!$certContent)
            throw new \Exception("Key content on table files is empty " . $certPath, 1);

        return $this->readCertificate($certContent->getContent(true), $certPassword);
    }

    protected function readCertificate(string $content, string $password): Certificate
    {
        try {
            return Certificate::readPfx($content, $password);
        } catch (\Throwable $exception) {
            $pfx = tempnam(sys_get_temp_dir(), 'nfe-pfx-');
            $pass = tempnam(sys_get_temp_dir(), 'nfe-pass-');
            $pem = tempnam(sys_get_temp_dir(), 'nfe-pem-');
            if (!$pfx || !$pass || !$pem) {
                throw $exception;
            }
            try {
                chmod($pfx, 0600);
                chmod($pass, 0600);
                chmod($pem, 0600);
                file_put_contents($pfx, $content);
                file_put_contents($pass, $password);
                $command = sprintf(
                    '/usr/bin/openssl pkcs12 -legacy -in %s -passin file:%s -nodes -out %s 2>/dev/null',
                    escapeshellarg($pfx),
                    escapeshellarg($pass),
                    escapeshellarg($pem)
                );
                exec($command, $output, $status);
                if ($status !== 0) {
                    throw $exception;
                }
                $pemContent = (string) file_get_contents($pem);
                preg_match('/-----BEGIN PRIVATE KEY-----.*?-----END PRIVATE KEY-----/s', $pemContent, $privateKey);
                preg_match('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pemContent, $certificate);
                if (empty($privateKey[0]) || empty($certificate[0])) {
                    throw $exception;
                }
                return new Certificate(
                    new \NFePHP\Common\Certificate\PrivateKey($privateKey[0]),
                    new \NFePHP\Common\Certificate\PublicKey($certificate[0]),
                    new \NFePHP\Common\Certificate\CertificationChain('')
                );
            } finally {
                @unlink($pfx);
                @unlink($pass);
                @unlink($pem);
            }
        }
    }

    protected function configValue($provider, string $key): ?string
    {
        $config = $this->manager->getRepository(Config::class)->findOneBy([
            'people' => $provider,
            'configKey' => $key,
        ]);

        return $config ? trim((string) $config->getConfigValue()) : null;
    }

    protected function getSignData(Order $order)
    {

        $provider = $order->getProvider();
        $document = $provider->getOneDocument();

        /**
         * @var \ControleOnline\Entity\Address $providerAddress
         */
        $providerAddress = $provider->getAddress()[0];

        $arr = [
            "atualizacao" => date('Y-m-d H:m:i'),
            "tpAmb" => 2, //2 - Homologação / 1 - Produção
            "razaosocial" => $provider->getName(),
            "cnpj" => $document->getDocument(),
            //"cpf" => "00000000000",
            "siglaUF" => $providerAddress->getStreet()->getDistrict()->getCity()->getState()->getUf(),
            "schemes" => "PL_CTe_300",
            "versao" => $this->version,
            "proxyConf" => [
                "proxyIp" => "",
                "proxyPort" => "",
                "proxyUser" => "",
                "proxyPass" => ""
            ]
        ];

        return json_encode($arr);
    }

    protected function makeTransp(Order $order)
    {
        //transp OBRIGATÓRIA
        $std = new \stdClass();
        $this->make->tagtransp($std);
    }


    protected function makePag(array|Order $orders)
    {
        //pag OBRIGATÓRIA
        $std = new \stdClass();
        $std->vTroco = 0;
        $this->make->tagpag($std);
    }


    protected function makedetPag(array|Order $orders)
    {
        //detPag OBRIGATÓRIA
        $orders = $orders instanceof Order ? [$orders] : $orders;
        $total = array_reduce(
            $orders,
            static fn (float $sum, Order $order): float => $sum + (float) $order->getPrice(),
            0.0
        );
        $std = new \stdClass();
        $std->indPag = '0';
        $std->xPag = NULL;
        $std->tPag = '01';
        $std->vPag = round($total, 2);
        $this->make->tagdetpag($std);
    }
    protected function makeInfRespTec()
    {

        $std = new \stdClass();
        $std->CNPJ = '99999999999999'; //CNPJ da pessoa jurídica responsável pelo sistema utilizado na emissão do documento fiscal eletrônico
        $std->xContato = 'Fulano de Tal'; //Nome da pessoa a ser contatada
        $std->email = 'fulano@soft.com.br'; //E-mail da pessoa jurídica a ser contatada
        $std->fone = '1155551122'; //Telefone da pessoa jurídica/física a ser contatada
        //$std->CSRT = 'G8063VRTNDMO886SFNK5LDUDEI24XJ22YIPO'; //Código de Segurança do Responsável Técnico
        //$std->idCSRT = '01'; //Identificador do CSRT
        $this->make->taginfRespTec($std);
    }


    protected function getCodMunicipio($mun, $uf)
    {

        /**
         * @todo
         */
        $cod['sp'] = [
            'Guarulhos' => '4108304',
            'São Paulo' => '4108304'
        ];

        $code = $this->manager->getConnection()->fetchOne(
            'SELECT c.cod_ibge FROM city c JOIN state s ON s.id = c.state_id WHERE c.city = ? AND s.UF = ?',
            [$mun, $uf]
        );
        if (!$code) {
            throw new \RuntimeException(sprintf('Município %s/%s não possui código IBGE cadastrado.', $mun, $uf));
        }
        return (string) $code;
    }
    protected function getLastFiscalNumber($provider)
    {
        if ($this->model === '99') {
            $value = $this->configValue($provider, 'receita-federal-nfse-last-number');
            if ($value === null || $value === '') {
                throw new \RuntimeException('O último número da NFS-e não está configurado.');
            }

            return ((int) $value) + 1;
        }

        $prefix = $this->model === '65' ? 'receita-federal-nfce' : 'receita-federal-nfe';
        $serie = $this->configValue($provider, $prefix . '-serie') ?: '1';
        $configuredNext = (int) ($this->configValue($provider, $prefix . '-next-number') ?: 0);
        $lastRegistered = (int) ($this->configValue($provider, $prefix . '-last-number') ?: 0);
        $lastIssued = $this->getLastIssuedFiscalNumber($provider, $serie);

        // Never reuse a number: the configured next number (e.g. continuing another issuer)
        // only wins when it is ahead of everything already issued in this series.
        return max(1, $configuredNext, $lastRegistered + 1, $lastIssued + 1);
    }

    protected function getLastIssuedFiscalNumber($provider, string $serie): int
    {
        if (!$provider || !method_exists($provider, 'getId') || !$provider->getId()) {
            return 0;
        }

        $value = $this->manager->getConnection()->fetchOne(
            'SELECT MAX(CAST(fiscal_number AS UNSIGNED)) FROM invoice_tax'
            . ' WHERE provider_id = :provider AND invoice_model = :model'
            . ' AND fiscal_number IS NOT NULL'
            . ' AND (fiscal_series = :serie OR CAST(fiscal_series AS UNSIGNED) = :serieNumber)',
            [
                'provider' => $provider->getId(),
                'model' => (int) $this->model,
                'serie' => $serie,
                'serieNumber' => (int) $serie,
            ]
        );

        return (int) ($value ?: 0);
    }

    public function registerFiscalNumber(Order $order, int $number): void
    {
        if ($number <= 0 || !in_array($this->model, ['55', '65', '99'], true)) {
            return;
        }

        $key = match ($this->model) {
            '65' => 'receita-federal-nfce-last-number',
            '99' => 'receita-federal-nfse-last-number',
            default => 'receita-federal-nfe-last-number',
        };
        $config = $this->manager->getRepository(Config::class)->findOneBy([
            'people' => $order->getProvider(),
            'configKey' => $key,
        ]);
        if ($config && (int) $config->getConfigValue() < $number) {
            $config->setConfigValue((string) $number);
            $this->manager->persist($config);
        }
    }

    protected function montaChave($cUF, $ano, $mes, $cnpj, $mod, $serie, $numero, $tpEmis, $codigo = '')
    {
        if ($codigo == '') {
            $codigo = $numero;
        }
        $forma = "%02d%02d%02d%s%02d%03d%09d%01d%08d";
        $chave = sprintf(
            $forma,
            $cUF,
            $ano,
            $mes,
            $cnpj,
            $mod,
            $serie,
            $numero,
            $tpEmis,
            $codigo
        );
        return $chave . $this->calculaDV($chave);
    }


    protected function sendData($xml)
    {

        //Envia lote e autoriza
        $axmls[] = $xml;
        $lote = substr(str_replace(',', '', number_format(microtime(true) * 1000000, 0)), 0, 15);
        $res = $this->tools->sefazEnviaLote($axmls, $lote);

        //Converte resposta
        $stdCl = new Standardize($res);
        //Output array
        $arr = $stdCl->toArray();
        //print_r($arr);
        //Output object
        $std = $stdCl->toStd();

        if ($std->cStat != 103) { //103 - Lote recebido com Sucesso
            //processa erros
            print_r($arr);
        }

        //Consulta Recibo
        $res = $this->tools->sefazConsultaRecibo($std->infRec->nRec);
        $stdCl = new Standardize($res);
        $arr = $stdCl->toArray();
        $std = $stdCl->toStd();
        if ($std->protCTe->infProt->cStat == 100) { //Autorizado o uso do CT-e
            //adicionar protocolo
        }
        echo '<pre>';
        print_r($arr);
    }

    protected function calculaDV($chave43)
    {
        $multiplicadores = array(2, 3, 4, 5, 6, 7, 8, 9);
        $iCount = 42;
        $somaPonderada = 0;
        while ($iCount >= 0) {
            for ($mCount = 0; $mCount < count($multiplicadores) && $iCount >= 0; $mCount++) {
                $num = (int) substr($chave43, $iCount, 1);
                $peso = (int) $multiplicadores[$mCount];
                $somaPonderada += $num * $peso;
                $iCount--;
            }
        }
        $resto = $somaPonderada % 11;
        if ($resto == '0' || $resto == '1') {
            $cDV = 0;
        } else {
            $cDV = 11 - $resto;
        }
        return (string) $cDV;
    }

    public function  getNfNumber($xml)
    {
        return 1;
    }

    protected function persist(Order $order, $xml)
    {
        $provider = $order->getProvider();
        $invoiceTax = new SalesInvoiceTax();
        $invoiceTax->setInvoice($xml);
        $invoiceTax->setInvoiceNumber($this->getNfNumber($xml));

        $this->manager->persist($invoiceTax);
        $this->manager->flush();


        $orderInvoiceTax = new OrderInvoiceTax();
        $orderInvoiceTax->setOrder($order);
        $orderInvoiceTax->setInvoiceType(57);
        $orderInvoiceTax->setInvoiceTax($invoiceTax);
        $orderInvoiceTax->setIssuer($provider);

        $this->manager->persist($orderInvoiceTax);
        $this->manager->flush();
    }
}
