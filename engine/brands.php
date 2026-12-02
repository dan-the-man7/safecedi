<?php
declare(strict_types=1);

namespace SafeCedi;

/**
 * Ghanaian mobile-money, telecom, banking and public-service brands commonly
 * impersonated in SMS/WhatsApp phishing links.
 *
 * Honesty note for viva / review:
 *   - Five domains are verified against M2's allowlist in database/seed.sql:
 *     mtn.com.gh, telecel.com.gh, ecg.com.gh, gcb.com.gh, ghanapost.com.gh.
 *   - The remaining entries were compiled from memory as a provisional list
 *     and must be confirmed with the team / M5 before quoting false-positive
 *     rates on live Ghanaian links.
 */
final class Brands
{
    /** @var array<string, list<string>> brand token => official domains */
    public const LIST = [
        // Verified via M2's allowlist
        'mtn'        => ['mtn.com.gh', 'mtn.com'],
        'telecel'    => ['telecel.com.gh'],
        'ecg'        => ['ecg.com.gh'],
        'gcb'        => ['gcb.com.gh'],
        'ghanapost'  => ['ghanapost.com.gh'],

        // Provisional / unverified Ghanaian targets
        'momo'       => ['mtn.com.gh'],
        'vodafone'   => ['vodafone.com.gh', 'telecel.com.gh'],
        'airteltigo' => ['airteltigo.com.gh'],
        'ecobank'    => ['ecobank.com'],
        'absa'       => ['absa.com.gh'],
        'stanbic'    => ['stanbicbank.com.gh'],
        'fidelity'   => ['fidelitybank.com.gh'],
        'calbank'    => ['calbank.net'],
        'gra'        => ['gra.gov.gh'],
        'dvla'       => ['dvla.gov.gh'],
        'nhis'       => ['nhis.gov.gh'],
        'ssnit'      => ['ssnit.org.gh'],
    ];

    /** @return list<string> */
    public static function officialDomains(): array
    {
        $all = [];
        foreach (self::LIST as $domains) {
            foreach ($domains as $d) {
                $all[] = $d;
            }
        }
        return array_values(array_unique($all));
    }

    /** True when $host is an official domain or a subdomain of one. */
    public static function isOfficialHost(string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));
        if ($host === '') {
            return false;
        }
        foreach (self::officialDomains() as $official) {
            if ($host === $official || str_ends_with($host, '.' . $official)) {
                return true;
            }
        }
        return false;
    }
}
