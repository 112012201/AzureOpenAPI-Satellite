<?php

/**
 * CDN statistics API credentials — copy to conf/cdn.php with mode 0600.
 * Do not commit conf/cdn.php or paste its values into chat/logs.
 *
 * EdgeOne and Tencent Cloud CDN share one Tencent Cloud account/credential pair.
 * Both APIs need read permission for the account's CDN/TEO resources.
 */
return array(
    'tencentcloud' => array(
        'secret_id'       => 'AKID...',
        'secret_key'      => '...',
        // Optional session token for temporary credentials.
        // 'token'        => '',
        // EdgeOne site id. Leave empty to query '*' (account-level permission).
        'edgeone_zone_id' => 'zone-...',
        'edgeone_domain'  => 'satellite.api.authskin.xyz',
        'cdn_domain'      => 'satellite.cdn.authskin.xyz',
    ),
    // AnyCDN is not wired to an API yet; its row shows probe state and "—" traffic.
    // 'anycdn' => array( ... ),
);
