<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory;
use RuntimeException;

/**
 * Извлечь читаемый текст из .doc/.docx.
 *
 * Только текст — форматирование, изображения и колонтитулы теряются
 * намеренно: RAGService ищет по смыслу текста, и разметка ему не нужна.
 */
final class DocumentTextExtractor
{
    public function extract(string $path, string $extension): string
    {
        try {
            $reader = $extension === 'doc' ? IOFactory::createReader('MsDoc') : IOFactory::createReader('Word2007');
            $document = $reader->load($path);
        } catch (\Throwable $e) {
            throw new RuntimeException('Документ повреждён или формат не распознан: '.$e->getMessage(), previous: $e);
        }

        $parts = [];

        foreach ($document->getSections() as $section) {
            $parts[] = $this->textOf($section);
        }

        $text = trim(implode("\n\n", array_filter($parts, static fn (string $part): bool => $part !== '')));

        if ($text === '') {
            throw new RuntimeException('В документе не нашлось текста.');
        }

        return $text;
    }

    private function textOf(AbstractContainer $container): string
    {
        $lines = [];

        foreach ($container->getElements() as $element) {
            $lines[] = match (true) {
                $element instanceof Text => $element->getText(),
                $element instanceof TextRun => $this->textOf($element),
                $element instanceof Table => $this->textOfTable($element),
                $element instanceof AbstractContainer => $this->textOf($element),
                default => '',
            };
        }

        return implode("\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    private function textOfTable(Table $table): string
    {
        $lines = [];

        foreach ($table->getRows() as $row) {
            $cells = [];

            foreach ($row->getCells() as $cell) {
                $cells[] = $this->textOf($cell);
            }

            $lines[] = implode(' | ', array_filter($cells, static fn (string $cell): bool => $cell !== ''));
        }

        return implode("\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
    }
}
