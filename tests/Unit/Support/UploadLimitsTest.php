<?php

use App\Http\Requests\WastageRequest;
use App\Support\UploadLimits;

/**
 * A wastage record sends every line's evidence photos in one save. On 2026-12-21 a record of
 * 27 lines was answered with nginx's bare "413 Request Entity Too Large" page: default.conf set
 * no client_max_body_size (nginx's own is 1 MB), and behind it PHP's defaults (2 MB a file,
 * 8 MB a request, 20 files a request) would have refused it next. The three limits live in
 * three files, which is what this keeps in step.
 */
it('reads an ini size in bytes, and no limit as null', function () {
    expect(UploadLimits::bytes('8M'))->toBe(8 * 1024 * 1024)
        ->and(UploadLimits::bytes('1G'))->toBe(1024 ** 3)
        ->and(UploadLimits::bytes('512k'))->toBe(512 * 1024)
        ->and(UploadLimits::bytes('2097152'))->toBe(2097152)
        ->and(UploadLimits::bytes(' 20M '))->toBe(20 * 1024 * 1024)
        ->and(UploadLimits::bytes('0'))->toBeNull()
        ->and(UploadLimits::bytes('-1'))->toBeNull()
        ->and(UploadLimits::bytes(''))->toBeNull()
        ->and(UploadLimits::bytes(null))->toBeNull();
});

it('gives a page the smallest of the web server, PHP and its own limits', function () {
    $mb = 1024 * 1024;

    // The image's own PHP settings: what production ran with until the limits were raised.
    expect(UploadLimits::from('20', '2M', '8M', 5 * $mb))->toBe([
        'max_files' => 20,
        'max_file_bytes' => 2 * $mb,
        // 1 MB of a request is kept for the form's own fields.
        'max_request_bytes' => 7 * $mb,
    ]);

    // What startup.sh sets: the page's 5 MB photo rule is then the smaller file limit.
    expect(UploadLimits::from('300', '20M', '100M', 5 * $mb))->toBe([
        'max_files' => 300,
        'max_file_bytes' => 5 * $mb,
        'max_request_bytes' => 99 * $mb,
    ]);

    // PHP set to no limit of its own: the web server's is what is left.
    expect(UploadLimits::from('0', '0', '0'))->toBe([
        'max_files' => UploadLimits::MAX_FILES,
        'max_file_bytes' => UploadLimits::REQUEST_MAX_MB * $mb,
        'max_request_bytes' => (UploadLimits::REQUEST_MAX_MB - 1) * $mb,
    ]);

    // A PHP request limit above the web server's cannot raise it.
    expect(UploadLimits::from('20', '2G', '1G')['max_request_bytes'])->toBe((UploadLimits::REQUEST_MAX_MB - 1) * $mb);
});

it('keeps the web server and PHP limits of the deployment in step with UploadLimits', function () {
    $root = dirname(__DIR__, 3);
    $nginx = file_get_contents($root.'/default.conf');
    $startup = file_get_contents($root.'/startup.sh');

    // nginx: inside the server block, or its default of 1 MB applies again.
    expect(preg_match('/server\s*\{.*^\s*client_max_body_size\s+(\d+)m;/ms', $nginx, $match))->toBe(1)
        ->and((int) $match[1])->toBe(UploadLimits::REQUEST_MAX_MB);

    // PHP: written at boot, before php-fpm starts.
    expect($startup)->toContain('post_max_size='.UploadLimits::REQUEST_MAX_MB.'M')
        ->and($startup)->toContain('upload_max_filesize='.UploadLimits::FILE_MAX_MB.'M')
        ->and($startup)->toContain('max_file_uploads='.UploadLimits::MAX_FILES)
        ->and(strpos($startup, 'zz-david-uploads.ini'))->toBeLessThan(strpos($startup, 'Handing over to php-fpm'));

    // Every photo a wastage line may carry fits in what PHP is told to take.
    expect(WastageRequest::IMAGE_MAX_KB * 1024)->toBeLessThanOrEqual(UploadLimits::FILE_MAX_MB * 1024 * 1024);
});

it('shrinks wastage evidence photos on both pages and checks a save before it is sent', function () {
    $pages = dirname(__DIR__, 3).'/resources/js/Pages/Wastage';

    foreach (['Create.vue', 'Edit.vue'] as $page) {
        $source = file_get_contents($pages.'/'.$page);

        expect($source)->toContain(':target-size-kb="EVIDENCE_PHOTO_MAX_KB"')
            ->and($source)->toContain(':max-dimension="EVIDENCE_PHOTO_MAX_DIMENSION"')
            ->and($source)->toContain('uploadProblem(cartItems.value.flatMap(item => item.images || []), props.uploadLimits)');
    }
});
