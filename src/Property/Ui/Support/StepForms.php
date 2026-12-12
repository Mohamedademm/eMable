<?php

declare(strict_types=1);

namespace App\Property\Ui\Support;

use App\Identity\Domain\User;
use App\Property\Application\ListingService;
use App\Property\Application\PropertyService;
use App\Property\Domain\Amenity;
use App\Property\Domain\City;
use App\Property\Domain\District;
use App\Property\Domain\Listing;
use App\Property\Domain\Operation;
use App\Property\Domain\Price;
use App\Property\Domain\PriceMode;
use App\Property\Domain\PropertyDetails;
use App\Property\Domain\PropertyType;
use App\Property\Domain\RentPeriod;
use App\Property\Ui\Form\ContactFormType;
use App\Property\Ui\Form\DescriptionFormType;
use App\Property\Ui\Form\DetailsFormType;
use App\Property\Ui\Form\LocationFormType;
use App\Property\Ui\Form\TypeFormType;
use App\Shared\Domain\Money\Money;
use Symfony\Component\Form\FormTypeInterface;

/**
 * Relie chaque etape de l'assistant a son formulaire et au domaine : donnees initiales (lues sur le bien/l'annonce)
 * et enregistrement (via PropertyService / ListingService : Voter + domaine + audit + historique, un flush par action).
 *
 * Les formulaires ne portent JAMAIS le statut, le proprietaire, l'organisation, la reference ou la version :
 * ces champs n'existent dans aucune etape, donc aucune affectation en masse n'est possible.
 */
final class StepForms
{
    public function __construct(
        private readonly PropertyService $properties,
        private readonly ListingService $listings,
    ) {
    }

    /**
     * @return class-string<FormTypeInterface<array<string, mixed>>>
     */
    public function formType(WizardStep $step): string
    {
        return match ($step) {
            WizardStep::Type => TypeFormType::class,
            WizardStep::Location => LocationFormType::class,
            WizardStep::Details => DetailsFormType::class,
            WizardStep::Description => DescriptionFormType::class,
            WizardStep::Contact => ContactFormType::class,
            default => throw new \LogicException(\sprintf('Step "%s" has no form.', $step->value)),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function initialData(WizardStep $step, Listing $listing): array
    {
        $property = $listing->getProperty();

        return match ($step) {
            WizardStep::Type => ['type' => $property->getType()],
            WizardStep::Location => [
                'city' => $property->getCity(),
                'district' => $property->getDistrict(),
                'addressLine' => $property->getAddressLine(),
                'latitude' => $property->getLatitude(),
                'longitude' => $property->getLongitude(),
                'hideExactAddress' => $property->isExactAddressHidden(),
            ],
            WizardStep::Details => [
                'livingArea' => $property->getLivingArea(),
                'landArea' => $property->getLandArea(),
                'rooms' => $property->getRooms(),
                'bedrooms' => $property->getBedrooms(),
                'bathrooms' => $property->getBathrooms(),
                'floor' => $property->getFloor(),
                'yearBuilt' => $property->getYearBuilt(),
                'newBuild' => $property->isNewBuild(),
                'amenities' => $property->getAmenities(),
            ],
            WizardStep::Description => $this->descriptionData($listing),
            WizardStep::Contact => [
                'contactName' => $listing->getContactName(),
                'contactPhone' => $listing->getContactPhone(),
                'contactEmail' => $listing->getContactEmail(),
            ],
            default => [],
        };
    }

    /**
     * Enregistre les donnees VALIDEES d'une etape.
     *
     * @param array<string, mixed> $data
     *
     * @throws \App\Shared\Domain\DomainError regle du domaine refusee (le message est un code de traduction)
     */
    public function save(WizardStep $step, User $actor, Listing $listing, array $data): void
    {
        $property = $listing->getProperty();

        switch ($step) {
            case WizardStep::Type:
                $type = $data['type'] ?? null;
                if ($type instanceof PropertyType) {
                    $this->properties->changeType($actor, $property, $type);
                }
                break;

            case WizardStep::Location:
                $city = $data['city'] ?? null;
                $district = $data['district'] ?? null;
                if ($city instanceof City) {
                    $this->properties->relocate(
                        $actor,
                        $property,
                        $city,
                        $district instanceof District ? $district : null,
                        self::text($data['addressLine'] ?? null),
                        self::text($data['latitude'] ?? null),
                        self::text($data['longitude'] ?? null),
                        true === ($data['hideExactAddress'] ?? false),
                    );
                }
                break;

            case WizardStep::Details:
                // Construction AVANT toute ecriture : une valeur hors bornes leve ici, sans rien avoir change.
                $details = new PropertyDetails(
                    self::int($data['livingArea'] ?? null),
                    self::int($data['landArea'] ?? null),
                    self::int($data['rooms'] ?? null),
                    self::int($data['bedrooms'] ?? null),
                    self::int($data['bathrooms'] ?? null),
                    self::int($data['floor'] ?? null),
                    self::int($data['yearBuilt'] ?? null),
                    true === ($data['newBuild'] ?? false),
                );
                $this->properties->changeDetails($actor, $property, $details);
                $amenities = array_values(array_filter((array) ($data['amenities'] ?? []), static fn (mixed $a): bool => $a instanceof Amenity));
                $this->properties->syncAmenities($actor, $property, $amenities);
                break;

            case WizardStep::Description:
                // Le prix est construit (et valide) AVANT d'ecrire quoi que ce soit.
                $price = $this->price($listing->getOperation(), $data);
                $this->listings->editContent($actor, $listing, self::text($data['title'] ?? null) ?? '', self::text($data['description'] ?? null) ?? '');
                $this->listings->changePrice($actor, $listing, $price);
                break;

            case WizardStep::Contact:
                $this->listings->changeContact(
                    $actor,
                    $listing,
                    self::text($data['contactName'] ?? null),
                    self::text($data['contactPhone'] ?? null),
                    self::text($data['contactEmail'] ?? null),
                );
                break;

            default:
                throw new \LogicException(\sprintf('Step "%s" has no form.', $step->value));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function descriptionData(Listing $listing): array
    {
        $price = $listing->getPrice();
        $data = [
            'title' => $listing->getTitle(),
            'description' => $listing->getDescription(),
            'priceMode' => $price->mode->value,
            'amount' => null === $price->money ? null : self::trimDecimal($price->money->toDecimalString()),
        ];
        if (Operation::Rent === $listing->getOperation()) {
            $data['rentPeriod'] = $price->period?->value;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function price(Operation $operation, array $data): Price
    {
        $mode = PriceMode::tryFrom((string) ($data['priceMode'] ?? '')) ?? PriceMode::OnRequest;

        $price = match ($mode) {
            PriceMode::Fixed => Price::fixed(
                Money::fromDecimal((string) self::text($data['amount'] ?? null), 'TND'),
                Operation::Rent === $operation ? RentPeriod::tryFrom((string) ($data['rentPeriod'] ?? '')) : null,
            ),
            PriceMode::Free => Price::free(),
            PriceMode::OnRequest => Price::onRequest(),
        };
        $price->assertCompatibleWith($operation);

        return $price;
    }

    private static function text(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return '' === $value ? null : $value;
    }

    private static function int(mixed $value): ?int
    {
        return \is_int($value) ? $value : null;
    }

    /** "250000.000" => "250000" ; "1200.500" => "1200.5" (affichage dans le champ montant). */
    private static function trimDecimal(string $decimal): string
    {
        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }
}
