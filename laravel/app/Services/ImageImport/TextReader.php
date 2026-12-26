<?php

namespace App\Services\ImageImport;

/**
 * Reads the words in an image (optional). The importer works without one: it then finds
 * where the text is and puts placeholder words there for the admin to type over.
 */
interface TextReader
{
    /** True when the reader is set up (package installed, credentials present). */
    public function available(): bool;

    /**
     * @return array{blocked: bool, reason: string, items: list<array{text: string, x: int, y: int, w: int, h: int, align: string, family: string, bold: bool, font?: string, free_font?: string, weight?: ?int, italic?: ?bool}>}
     *         boxes in pixels of the given image
     */
    public function read(string $pngPath, int $width, int $height): array;
}
