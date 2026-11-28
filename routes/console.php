<?php

use App\CachedItemReader;
use App\UpdateItemService;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\OutputInterface;

Artisan::command('item:show {id}', function (CachedItemReader $reader): int {
    $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($id === false) {
        $this->error('Provide a positive integer item ID.');

        return 1;
    }

    $result = $reader->read($id);

    if ($result === null) {
        $this->error('Item not found.');

        return 1;
    }

    $this->output->writeln(
        json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        OutputInterface::OUTPUT_RAW,
    );

    return 0;
})->purpose('Read an item through Redis and the database fallback');

Artisan::command('item:update {id} {description}', function (UpdateItemService $items): int {
    $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $description = trim($this->argument('description'));

    if ($id === false || $description === '') {
        $this->error('Provide a positive integer item ID and a description.');

        return 1;
    }

    if (! $items->update($id, $description)) {
        $this->error('Item not found.');

        return 1;
    }

    $this->info('Item updated.');

    return 0;
})->purpose('Update an item and advance its cache revision');
