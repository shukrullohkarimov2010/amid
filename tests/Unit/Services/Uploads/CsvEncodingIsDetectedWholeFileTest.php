<?php

declare(strict_types=1);

use App\Services\Uploads\CsvRowSource;
use App\Support\TextEncoding;

/*
 * Кодировка csv определяется по началу файла, а граница образца падает на
 * произвольный байт. Файл на русском языке — это двухбайтовые буквы, и в
 * половине случаев образец обрывался посреди буквы: корректный UTF-8 файл
 * объявлялся Windows-1251, все данные читались неверно («Р“РёРїРµСЂ…»), а отчёт
 * о загрузке писал «проверено». Тест строит именно такой файл, а не короткий:
 * на файле меньше образца ошибка не воспроизводится вовсе.
 */

const CSV_SAMPLE_BYTES = 65536;

/**
 * Файл больше образца. Для UTF-8 длина последнего столбца шапки подбирается
 * так, чтобы граница образца точно пришлась на середину буквы.
 */
function csvLargerThanTheSample(string $encoding, bool $cutInsideALetter): string
{
    for ($pad = 0; $pad < 4; $pad++) {
        $text = 'Дата;Склад;Категория;Выручка;Количество'.str_repeat('x', $pad)."\n";

        for ($i = 0; $i < 1500; $i++) {
            $text .= sprintf("2026-09-01;Гипермаркет Воронеж Новый;Алкогольная продукция;%d;12,5\n", 100 + $i);
        }

        if ($encoding === 'cp1251') {
            $text = mb_convert_encoding($text, 'CP1251', 'UTF-8');
        }

        $sample = substr($text, 0, CSV_SAMPLE_BYTES);

        if ($encoding !== 'utf8' || mb_check_encoding($sample, 'UTF-8') !== $cutInsideALetter) {
            break;
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'csv');
    file_put_contents($path, $text);

    return $path;
}

test('a utf-8 sample that ends inside a letter is still utf-8', function (): void {
    $path = csvLargerThanTheSample('utf8', true);
    $sample = (string) file_get_contents($path, false, null, 0, CSV_SAMPLE_BYTES);

    expect(mb_check_encoding($sample, 'UTF-8'))->toBeFalse('предпосылка: образец оборван посреди буквы')
        ->and(TextEncoding::isUtf8($sample))->toBeTrue();

    unlink($path);
});

test('the csv reader keeps cyrillic intact when the sample is cut inside a letter', function (): void {
    $path = csvLargerThanTheSample('utf8', true);

    $rows = iterator_to_array((new CsvRowSource($path))->rows());

    expect($rows[1][0])->toBe('Дата')
        ->and($rows[2][1])->toBe('Гипермаркет Воронеж Новый')
        ->and($rows[2][2])->toBe('Алкогольная продукция');

    unlink($path);
});

test('a real windows-1251 file is still converted', function (): void {
    $path = csvLargerThanTheSample('cp1251', false);

    $rows = iterator_to_array((new CsvRowSource($path))->rows());

    expect($rows[1][0])->toBe('Дата')
        ->and($rows[2][2])->toBe('Алкогольная продукция');

    unlink($path);
});

test('plain ascii, an empty sample and windows-1251 text are told apart', function (): void {
    expect(TextEncoding::isUtf8('a,b,c'))->toBeTrue()
        ->and(TextEncoding::isUtf8(''))->toBeTrue()
        ->and(TextEncoding::isUtf8(mb_convert_encoding('Привет, мир', 'CP1251', 'UTF-8')))->toBeFalse();
});
