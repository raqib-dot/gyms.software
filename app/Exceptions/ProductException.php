<?php

namespace App\Exceptions;

use Exception;

class ProductException extends Exception
{
    public static function duplicateSku(string $sku): self
    {
        return new self("A product with SKU '{$sku}' already exists", 400);
    }

    public static function insufficientStock(string $productName): self
    {
        return new self("Insufficient stock for: {$productName}", 400);
    }

    public static function notFound(): self
    {
        return new self('Product not found', 404);
    }

    public static function cannotDelete(): self
    {
        return new self('Product cannot be deleted as it has associated transactions', 400);
    }

    public static function invalidBarcode(): self
    {
        return new self('Invalid barcode format', 400);
    }

    public static function categoryNotFound(): self
    {
        return new self('Product category not found', 404);
    }
}