<?php

use App\Support\Spreadsheet;
use Illuminate\Support\Str;

test('temp cleanup prunes spreadsheet files and empty folders older than an hour and keeps fresh ones', function () {
    $staleTmp = Spreadsheet::allocateTempXlsxPath('stale-check');
    $freshTmp = Spreadsheet::allocateTempXlsxPath('fresh-check');
    $staleEmptyDir = Spreadsheet::tempDirectory().DIRECTORY_SEPARATOR.'stale-empty-'.Str::ulid();
    $staleNestedDir = Spreadsheet::tempDirectory().DIRECTORY_SEPARATOR.'stale-nested-'.Str::ulid();
    $staleInnerFile = $staleNestedDir.DIRECTORY_SEPARATOR.'old.xml';
    $freshEmptyDir = Spreadsheet::tempDirectory().DIRECTORY_SEPARATOR.'fresh-empty-'.Str::ulid();

    mkdir($staleEmptyDir, 0755, true);
    mkdir($staleNestedDir, 0755, true);
    mkdir($freshEmptyDir, 0755, true);

    file_put_contents($staleTmp, 'stale');
    file_put_contents($freshTmp, 'fresh');
    file_put_contents($staleInnerFile, 'old');

    touch($staleTmp, time() - 7200);
    touch($freshTmp, time() - 60);
    touch($staleInnerFile, time() - 7200);
    touch($staleEmptyDir, time() - 7200);
    touch($staleNestedDir, time() - 7200);
    touch($freshEmptyDir, time() - 60);

    expect(Spreadsheet::pruneExpiredTempFiles(3600))->toBeGreaterThanOrEqual(4)
        ->and(file_exists($staleTmp))->toBeFalse()
        ->and(is_dir($staleEmptyDir))->toBeFalse()
        ->and(file_exists($staleInnerFile))->toBeFalse()
        ->and(is_dir($staleNestedDir))->toBeFalse()
        ->and(file_exists($freshTmp))->toBeTrue()
        ->and(is_dir($freshEmptyDir))->toBeTrue();

    @unlink($freshTmp);
});
