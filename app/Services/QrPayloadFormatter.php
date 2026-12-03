<?php

namespace App\Services;

final class QrPayloadFormatter
{
    public static function format(string $payload, array $data): string
    {
        $payload = trim($payload);
        $partNumber = trim((string) ($data['partNumber'] ?? ''));
        $serial = trim((string) ($data['serialNo'] ?? $data['serialNumber'] ?? ''));
        $quantityDigits = preg_replace('/\D/', '', (string) ($data['quantity'] ?? '')) ?? '';
        $serialDigits = preg_replace('/\D/', '', $serial) ?? '';

        if ($payload === '' || $partNumber === '' || $quantityDigits === '' || $serialDigits === '') {
            return $payload;
        }

        $pattern = '/^'.preg_quote($partNumber, '/').'[-\/]+(?<quantity>\d+)[-\/]+(?<serial>\d+)$/';
        if (preg_match($pattern, $payload, $parts) !== 1) {
            return $payload;
        }

        $qrQuantity = ltrim($parts['quantity'], '0');
        $rowQuantity = ltrim($quantityDigits, '0');
        $qrSerial = ltrim($parts['serial'], '0');
        $rowSerial = ltrim($serialDigits, '0');

        if ($qrQuantity !== $rowQuantity || $qrSerial !== $rowSerial) {
            return $payload;
        }

        return $partNumber.'/'.$parts['quantity'].'/'.$serialDigits;
    }
}
