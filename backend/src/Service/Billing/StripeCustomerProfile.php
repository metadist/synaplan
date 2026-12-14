<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\User;

/**
 * What a new Stripe customer is created with: the account's e-mail
 * address, its id, and the name and address the profile already holds.
 *
 * One place builds it, so every flow that has to create the customer first
 * sends the same thing: the subscription checkout and the top-up
 * ({@see \App\Controller\SubscriptionController}), and a reload by an
 * account that never paid ({@see Reload\ReloadCharger}).
 */
final class StripeCustomerProfile
{
    /**
     * The parameters of `Customer::create` for $user.
     *
     * An address is sent only when the profile's country looks like a
     * two-letter ISO 3166-1 code. The check is loose on purpose: Stripe is
     * the one that validates. A country written out ("Germany", "DEU") is
     * left out, because it would make Stripe refuse the whole call. What is
     * sent here is a first guess; the first paid checkout asks the person
     * for their billing address and overwrites it.
     *
     * @return array{
     *   email: string,
     *   name?: string,
     *   address?: array<string, string>,
     *   metadata: array{user_id: string},
     * }
     */
    public static function of(User $user): array
    {
        $payload = [
            'email' => $user->getMail(),
            'metadata' => [
                'user_id' => (string) $user->getId(),
            ],
        ];

        $details = $user->getUserDetails();

        $firstName = trim((string) ($details['firstName'] ?? $details['first_name'] ?? ''));
        $lastName = trim((string) ($details['lastName'] ?? $details['last_name'] ?? ''));
        $companyName = trim((string) ($details['companyName'] ?? ''));

        // A person's name comes before the company's.
        $personalName = trim($firstName.' '.$lastName);
        if ('' !== $personalName) {
            $payload['name'] = $personalName;
        } elseif ('' !== $companyName) {
            $payload['name'] = $companyName;
        }

        $country = trim((string) ($details['country'] ?? ''));
        if (1 === preg_match('/^[A-Za-z]{2}$/', $country)) {
            $address = ['country' => strtoupper($country)];
            $street = trim((string) ($details['street'] ?? ''));
            $zip = trim((string) ($details['zipCode'] ?? ''));
            $city = trim((string) ($details['city'] ?? ''));
            if ('' !== $street) {
                $address['line1'] = $street;
            }
            if ('' !== $zip) {
                $address['postal_code'] = $zip;
            }
            if ('' !== $city) {
                $address['city'] = $city;
            }
            $payload['address'] = $address;
        }

        return $payload;
    }
}
