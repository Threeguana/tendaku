<?php

$supabaseUrl = rtrim((string) env('SUPABASE_URL', ''), '/');
$supabaseBucket = (string) env('SUPABASE_S3_BUCKET', 'foto_produk');

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Media Upload Disk
    |--------------------------------------------------------------------------
    |
    | Disk untuk foto katalog yang tampil publik (produk & paket camping).
    | Default ke disk "public" (penyimpanan lokal). Ubah ke "supabase" lewat
    | env MEDIA_DISK agar foto tersimpan di Supabase Storage.
    |
    */

    'media_disk' => env('MEDIA_DISK', env('PRODUCT_PHOTOS_DISK', 'public')),

    /*
    |--------------------------------------------------------------------------
    | Document Upload Disk
    |--------------------------------------------------------------------------
    |
    | Disk untuk dokumen internal yang tidak boleh diakses publik (foto jaminan
    | KTP dan bukti transfer settlement). Default ke disk "public" agar
    | pengembangan lokal tetap jalan tanpa kredensial Supabase. Di produksi
    | set DOCUMENTS_DISK=supabase_private (bucket privat).
    |
    */

    'documents_disk' => env('DOCUMENTS_DISK', 'public'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        'supabase' => [
            'driver' => 's3',
            'key' => env('SUPABASE_S3_ACCESS_KEY_ID'),
            'secret' => env('SUPABASE_S3_SECRET_ACCESS_KEY'),
            'region' => env('SUPABASE_S3_REGION', 'ap-southeast-1'),
            'bucket' => $supabaseBucket,
            'url' => env('SUPABASE_STORAGE_URL', $supabaseUrl !== ''
                ? "{$supabaseUrl}/storage/v1/object/public/{$supabaseBucket}"
                : null),
            'endpoint' => env('SUPABASE_S3_ENDPOINT', $supabaseUrl !== ''
                ? str_replace('.supabase.co', '.storage.supabase.co', $supabaseUrl).'/storage/v1/s3'
                : null),
            'use_path_style_endpoint' => true,
            'throw' => true,
            'report' => false,
        ],

        /*
         * Bucket privat untuk dokumen internal (KTP & bukti transfer).
         * Tidak punya URL publik; file disajikan lewat route ber-otorisasi.
         */
        'supabase_private' => [
            'driver' => 's3',
            'key' => env('SUPABASE_S3_ACCESS_KEY_ID'),
            'secret' => env('SUPABASE_S3_SECRET_ACCESS_KEY'),
            'region' => env('SUPABASE_S3_REGION', 'ap-southeast-1'),
            'bucket' => env('SUPABASE_PRIVATE_S3_BUCKET', 'dokumen_internal'),
            'endpoint' => env('SUPABASE_S3_ENDPOINT', $supabaseUrl !== ''
                ? str_replace('.supabase.co', '.storage.supabase.co', $supabaseUrl).'/storage/v1/s3'
                : null),
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
