<?php

namespace App\Shared\Exceptions;

use RuntimeException;

class ApiException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function insufficientStock(array $shortages): self
    {
        return new self(409, 'INSUFFICIENT_STOCK',
            'الكمية المطلوبة غير متوفرة في المستودع لواحد أو أكثر من المنتجات. لم يُنشأ الطلب.',
            ['shortages' => $shortages]);
    }

    public static function warehouseUnavailable(): self
    {
        return new self(503, 'WAREHOUSE_UNAVAILABLE',
            'خدمة المستودع غير متاحة حالياً. حاول مرة أخرى بعد قليل.',
            [], ['Retry-After' => '5']);
    }

    public static function warehouseTimeout(): self
    {
        return new self(504, 'WAREHOUSE_TIMEOUT',
            'خدمة المستودع تأخرت في الرد. لم يُنفَّذ أي تغيير، حاول مرة أخرى.',
            [], ['Retry-After' => '5']);
    }

    public static function invalidTransition(string $from, string $to, array $allowed): self
    {
        return new self(422, 'INVALID_STATUS_TRANSITION',
            "لا يمكن نقل الطلب من الحالة {$from} إلى {$to}.",
            ['from' => $from, 'to' => $to, 'allowed' => $allowed]);
    }

    public static function unknownProducts(array $ids): self
    {
        return new self(422, 'UNKNOWN_PRODUCTS', 'بعض المنتجات المطلوبة غير موجودة.', ['product_ids' => array_values($ids)]);
    }
}
