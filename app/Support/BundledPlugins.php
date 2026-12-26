<?php
declare(strict_types=1);

namespace App\Support;

final class BundledPlugins
{
    public const LIST = [
        'api-book-scraper',
        'archives',
        'bibframe-linked-data',
        'book-club',
        'deezer',
        'desiderata',
        'dewey-editor',
        'digital-library',
        'discogs',
        'emeroteca',
        'frbr-lrm',
        'goodlib',
        'mobile-api',
        'musicbrainz',
        'ncip-server',
        'oai-pmh-server',
        'oidc-login',
        'open-library',
        'openurl-resolver',
        'resource-sync',
        'viaf-authority',
        'z39-server',
    ];

    private function __construct()
    {
    }
}
