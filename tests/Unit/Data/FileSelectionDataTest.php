<?php

use App\Data\Files\FileSelectionData;

it('parses file and folder ids from prefixed strings and ignores invalid entries', function () {
    $selection = FileSelectionData::fromIds([
        'file_12',
        'folder_5',
        'file_12',
        'file_0',
        'file_abc',
        'unknown_9',
        'folder_8',
    ]);

    expect($selection->fileIds)->toBe([12])
        ->and($selection->folderIds)->toBe([5, 8])
        ->and($selection->isEmpty())->toBeFalse()
        ->and($selection->isSingleFile())->toBeFalse()
        ->and($selection->singleFileId())->toBeNull();
});

it('recognizes an empty selection', function () {
    $selection = FileSelectionData::fromIds([]);

    expect($selection->isEmpty())->toBeTrue()
        ->and($selection->isSingleFile())->toBeFalse()
        ->and($selection->singleFileId())->toBeNull();
});

it('recognizes a single-file selection', function () {
    $selection = FileSelectionData::forSingleFile(42);

    expect($selection->isSingleFile())->toBeTrue()
        ->and($selection->singleFileId())->toBe(42)
        ->and($selection->isEmpty())->toBeFalse();
});

it('recognizes a single-folder selection as not a single file', function () {
    $selection = FileSelectionData::forSingleFolder(7);

    expect($selection->folderIds)->toBe([7])
        ->and($selection->fileIds)->toBe([])
        ->and($selection->isSingleFile())->toBeFalse()
        ->and($selection->singleFileId())->toBeNull();
});
