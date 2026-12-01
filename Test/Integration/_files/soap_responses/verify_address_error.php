<?php
/**
 * Canned TaxCloud `verifyAddress` response for an address TaxCloud cannot
 * verify (ErrNumber 97). A non-zero ErrNumber is a definitive answer about the
 * address, so the extension remembers it instead of asking again on every
 * totals pass, and the lookup goes ahead with the address as entered.
 */

declare(strict_types=1);

return [
    'VerifyAddressResult' => [
        'ErrNumber'      => 97,
        'ErrDescription' => 'Address not found.',
        'Address1'       => '',
        'Address2'       => '',
        'City'           => '',
        'State'          => '',
        'Zip5'           => '',
        'Zip4'           => '',
    ],
];
