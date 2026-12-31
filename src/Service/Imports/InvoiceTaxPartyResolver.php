<?php

namespace ControleOnline\Service\Imports;

use ControleOnline\Entity\Address;
use ControleOnline\Entity\Cep;
use ControleOnline\Entity\City;
use ControleOnline\Entity\District;
use ControleOnline\Entity\Document;
use ControleOnline\Entity\DocumentType;
use ControleOnline\Entity\Email;
use ControleOnline\Entity\Language;
use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\Phone;
use ControleOnline\Entity\State;
use ControleOnline\Entity\Street;
use Doctrine\ORM\EntityManagerInterface;

class InvoiceTaxPartyResolver
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function resolveParty(?array $party): ?People
    {
        if (!$party || ($party['document'] ?? '') === '') {
            return null;
        }

        $documentNumber = $this->digits($party['document']);
        $documentType = strlen($documentNumber) > 11 ? 'CNPJ' : 'CPF';
        $existing = $this->findParty($party);
        if ($existing instanceof People) {
            return $existing;
        }

        $people = new People();
        $people->setName($party['name'] ?: 'Name not given');
        $people->setAlias('');
        $people->setEnabled(true);
        $people->setPeopleType($documentType === 'CNPJ' ? 'J' : 'F');
        $people->setLanguage($this->resolveDefaultLanguage());

        if (($party['stateRegistration'] ?? '') !== '') {
            $people->addOtherInformations('stateRegistration', $party['stateRegistration']);
        }

        $this->entityManager->persist($people);
        $this->entityManager->flush();

        $document = new Document();
        $document->setDocument((int) $documentNumber);
        $document->setDocumentType($this->resolveDocumentType($documentType));
        $document->setPeople($people);
        $this->entityManager->persist($document);
        $this->entityManager->flush();

        return $people;
    }

    /** The person that holds the document of the party, without creating anything. */
    public function findParty(?array $party): ?People
    {
        $documentNumber = $this->digits($party['document'] ?? '');
        if ($documentNumber === '') {
            return null;
        }

        $documentType = $this->entityManager->getRepository(DocumentType::class)->findOneBy([
            'documentType' => strlen($documentNumber) > 11 ? 'CNPJ' : 'CPF',
        ]);
        $document = $documentType instanceof DocumentType
            ? $this->entityManager->getRepository(Document::class)->findOneBy([
                'document' => $documentNumber,
                'documentType' => $documentType,
            ])
            : null;

        return $document instanceof Document ? $document->getPeople() : null;
    }

    /**
     * Completes the registration of the issuer/carrier with the NF-e data (api-platform-accounting#68). Only empty
     * fields are filled, nothing is overwritten; a phone or e-mail already registered to anyone is left alone.
     *
     * @return list<string> fields filled (or that would be, on dry run)
     */
    public function completeRegistration(?People $people, ?array $party, bool $dryRun = false): array
    {
        if (!$people instanceof People || !$party) {
            return [];
        }

        $filled = [];
        $name = trim((string) ($party['name'] ?? ''));
        if ($name !== '' && in_array(strtolower(trim($people->getName())), ['', 'name not given'], true)) {
            $filled[] = 'name';
            $dryRun || $people->setName($name);
        }
        $tradeName = trim((string) ($party['tradeName'] ?? ''));
        if ($tradeName !== '' && trim((string) $people->getAlias()) === '') {
            $filled[] = 'alias';
            $dryRun || $people->setAlias($tradeName);
        }

        $informations = (array) $people->getOtherInformations(true);
        $stateRegistration = trim((string) ($party['stateRegistration'] ?? ''));
        if ($stateRegistration !== '' && empty($informations['stateRegistration'])) {
            $filled[] = 'stateRegistration';
            $dryRun || $people->addOtherInformations('stateRegistration', $stateRegistration);
        }

        $address = $party['address'] ?? [];
        $hasAddress = $people->getId() !== null
            && $this->entityManager->getRepository(Address::class)->findOneBy(['people' => $people]) !== null;
        if (!$hasAddress && $this->isCompleteAddress($address)) {
            $filled[] = 'address';
            $dryRun || $this->resolveAddress($people, $address);
        } elseif (!$hasAddress && trim((string) ($address['street'] ?? '')) !== '' && empty($informations['nfeAddress'])) {
            // The carrier block has no CEP nor district, which the address tables require: keep the text.
            $filled[] = 'nfeAddress';
            $dryRun || $people->addOtherInformations('nfeAddress', array_filter([
                'street' => $address['street'],
                'city' => $address['city'] ?? '',
                'state' => $address['state'] ?? '',
            ]));
        }

        $phone = $this->splitPhone($party['phone'] ?? '');
        if (
            $phone !== null
            && $this->entityManager->getRepository(Phone::class)->findOneBy(['people' => $people]) === null
            && $this->entityManager->getRepository(Phone::class)->findOneBy($phone) === null
        ) {
            $filled[] = 'phone';
            if (!$dryRun) {
                $entity = (new Phone())->setDdi($phone['ddi'])->setDdd($phone['ddd'])->setPhone($phone['phone'])->setPeople($people);
                $this->entityManager->persist($entity);
            }
        }

        $email = strtolower(trim((string) ($party['email'] ?? '')));
        if (
            $email !== '' && strlen($email) <= 50 && filter_var($email, FILTER_VALIDATE_EMAIL)
            && $this->entityManager->getRepository(Email::class)->findOneBy(['people' => $people]) === null
            && $this->entityManager->getRepository(Email::class)->findOneBy(['email' => $email]) === null
        ) {
            $filled[] = 'email';
            if (!$dryRun) {
                $this->entityManager->persist((new Email())->setEmail($email)->setPeople($people));
            }
        }

        // Flushed here: the carrier may be the issuer itself, and the next call must see what was just added.
        if ($filled !== [] && !$dryRun) {
            $this->entityManager->flush();
        }

        return $filled;
    }

    /** @return array{ddi:int,ddd:int,phone:int}|null Brazilian number with area code, as in enderEmit/fone. */
    public function splitPhone(mixed $value): ?array
    {
        $digits = ltrim($this->digits($value), '0');
        if (strlen($digits) !== 10 && strlen($digits) !== 11) {
            return null;
        }

        return ['ddi' => 55, 'ddd' => (int) substr($digits, 0, 2), 'phone' => (int) substr($digits, 2)];
    }

    private function isCompleteAddress(array $data): bool
    {
        foreach (['postalCode', 'street', 'district', 'city', 'state'] as $field) {
            if (trim((string) ($data[$field] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    public function resolvePartyAddress(?People $people, ?array $party): ?Address
    {
        if (!$people instanceof People || !is_array($party['address'] ?? null)) {
            return null;
        }

        return $this->resolveAddress($people, $party['address']);
    }

    public function ensureLink(People $company, ?People $people, string $linkType): void
    {
        if (!$people instanceof People || $company === $people) {
            return;
        }

        if ($people->getId() === null) {
            $this->entityManager->flush();
        }

        $link = $this->entityManager->getRepository(PeopleLink::class)->findOneBy([
            'company' => $company,
            'people' => $people,
            'linkType' => $linkType,
        ]);

        if ($link instanceof PeopleLink || $this->hasPendingLink($company, $people, $linkType)) {
            return;
        }

        $link = new PeopleLink();
        $link->setCompany($company);
        $link->setPeople($people);
        $link->setLinkType($linkType);
        $link->setEnabled(true);
        $this->entityManager->persist($link);
    }

    /**
     * A link persisted earlier in the same import is not visible to findOneBy until the flush: a note whose
     * carrier is the supplier itself asked for the same provider link twice and the flush failed on the
     * unique key (company, people, link_type), api-platform-accounting#66.
     */
    private function hasPendingLink(People $company, People $people, string $linkType): bool
    {
        foreach ($this->entityManager->getUnitOfWork()->getScheduledEntityInsertions() as $pending) {
            if (
                $pending instanceof PeopleLink
                && $pending->getCompany() === $company
                && $pending->getPeople() === $people
                && $pending->getLinkType() === $linkType
            ) {
                return true;
            }
        }

        return false;
    }

    private function resolveAddress(People $people, array $data): ?Address
    {
        $postalCode = $this->digits($data['postalCode'] ?? '');
        $streetName = trim((string) ($data['street'] ?? ''));
        $districtName = trim((string) ($data['district'] ?? ''));
        $cityName = trim((string) ($data['city'] ?? ''));
        $stateUf = strtoupper(trim((string) ($data['state'] ?? '')));

        if ($postalCode === '' || $streetName === '' || $districtName === '' || $cityName === '' || $stateUf === '') {
            return null;
        }

        $state = $this->entityManager->getRepository(State::class)->findOneBy(['uf' => $stateUf]);
        if (!$state instanceof State) {
            return null;
        }

        $city = $this->entityManager->getRepository(City::class)->findOneBy([
            'city' => $cityName,
            'state' => $state,
        ]);

        if (!$city instanceof City && ($data['cityCode'] ?? '') !== '') {
            $city = $this->entityManager->getRepository(City::class)->findOneBy([
                'cod_ibge' => (int) $data['cityCode'],
            ]);
        }

        if (!$city instanceof City) {
            $city = new City();
            $city->setCity($cityName);
            $city->setState($state);
            $city->setIbge(($data['cityCode'] ?? '') !== '' ? (int) $data['cityCode'] : null);
            $city->setSeo(false);
            $this->entityManager->persist($city);
            $this->entityManager->flush();
        }

        $district = $this->entityManager->getRepository(District::class)->findOneBy([
            'district' => $districtName,
            'city' => $city,
        ]);

        if (!$district instanceof District) {
            $district = new District();
            $district->setDistrict($districtName);
            $district->setCity($city);
            $this->entityManager->persist($district);
            $this->entityManager->flush();
        }

        $cep = $this->entityManager->getRepository(Cep::class)->findOneBy(['cep' => (int) $postalCode]);
        if (!$cep instanceof Cep) {
            $cep = new Cep();
            $cep->setCep((int) $postalCode);
            $this->entityManager->persist($cep);
            $this->entityManager->flush();
        }

        $street = $this->entityManager->getRepository(Street::class)->findOneBy([
            'street' => $streetName,
            'district' => $district,
        ]);

        if (!$street instanceof Street) {
            $street = new Street();
            $street->setStreet($streetName);
            $street->setDistrict($district);
            $street->setCep($cep);
            $street->setConfirmed(true);
            $this->entityManager->persist($street);
            $this->entityManager->flush();
        }

        $number = $this->normalizeAddressNumber($data['number'] ?? '');
        $complement = trim((string) ($data['complement'] ?? ''));
        $address = $this->entityManager->getRepository(Address::class)->findOneBy([
            'people' => $people,
            'street' => $street,
            'number' => $number,
            'complement' => $complement,
        ]);

        if ($address instanceof Address) {
            return $address;
        }

        $address = new Address();
        $address->setPeople($people);
        $address->setStreet($street);
        $address->setNumber($number);
        $address->setComplement($complement);
        $address->setNickname('NF-e');
        $address->setLatitude(0);
        $address->setLongitude(0);
        $address->setLocator('');
        $address->setOpeningTime(null);
        $address->setClosingTime(null);
        $address->setSearchFor('');
        $this->entityManager->persist($address);

        return $address;
    }

    private function resolveDefaultLanguage(): ?Language
    {
        return $this->entityManager->getRepository(Language::class)->findOneBy(['language' => 'pt-br']);
    }

    private function resolveDocumentType(string $documentType): DocumentType
    {
        $documentTypeEntity = $this->entityManager->getRepository(DocumentType::class)->findOneBy([
            'documentType' => $documentType,
        ]);

        if ($documentTypeEntity instanceof DocumentType) {
            return $documentTypeEntity;
        }

        $documentTypeEntity = new DocumentType();
        $documentTypeEntity->setDocumentType($documentType);
        $documentTypeEntity->setPeopleType($documentType === 'CNPJ' ? 'J' : 'F');
        $this->entityManager->persist($documentTypeEntity);
        $this->entityManager->flush();

        return $documentTypeEntity;
    }

    private function digits(mixed $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?: '';
    }

    private function normalizeAddressNumber(mixed $number): int
    {
        $digits = $this->digits($number);

        return $digits === '' ? 0 : (int) $digits;
    }
}
