<?php

$configuredRoots = array_values(array_filter(array_map(
    static fn (string $path): string => trim($path),
    explode(',', (string) env('IMPORT_ROOTS', '')),
)));

$importConfig = [
    // Root directories allowed for import browsing (absolute paths)
    'roots' => $configuredRoots,
    // Directory scanned for ebooks to file next to the matching audiobook folder. Empty disables ebook filing.
    'ebooks_path' => env('IMPORT_EBOOKS_PATH'),
    // Ebook file names are `<prefix>Title_-_Author.<ext>` ("_" stands for a space). Prefix is optional.
    'ebooks_filename_prefix' => (string) env('IMPORT_EBOOKS_FILENAME_PREFIX', ''),
    // Directory scanned for import-metadata JSON files (see abb_json_pattern) that are registered as
    // pending downloads. Empty disables registration.
    'abb_json_path' => env('IMPORT_ABB_JSON_PATH'),
    'abb_json_pattern' => (string) env('IMPORT_ABB_JSON_PATTERN', '*.abb-import.json'),
    // Allowed file extensions for import
    'allowed_extensions' => [
        'mp3',
        'm4b',
        'm4a',
        'aac',
        'flac',
        'ogg',
        'wav',
        'zip',
        'rar',
        '7z',
        'pdf',
        'epub',
        'txt',
    ],
];

if (!empty(env('IMPORT_ROOT_1'))) {
    $importConfig['roots'][] = env('IMPORT_ROOT_1');
}

return $importConfig;
