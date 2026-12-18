<?php

declare(strict_types=1);

namespace CMI\Api;

use CMI\Support\Amount;
use CMI\Support\Values;

/**
 * Reading CMI order statuses: TRANS_STAT codes, amounts in cents, ORDERSTATUS name:value text
 * and the TRXn lines of an order history.
 *
 * @internal
 */
final class OrderStatusParser
{
    /** The TRXn columns, in CMI's order. */
    private const HISTORY_COLUMNS = [
        'chargeType', 'statusCode', 'originalAmount', 'capturedAmount', 'authorizedAt', 'capturedAt',
        'voidedAt', 'hostRefNum', 'authCode', 'hostReturnCode', 'transId', 'settleId', 'xid', 'cavv',
        'eci', 'mdStatus',
    ];

    private const TAIL_COLUMNS = ['hostRefNum', 'authCode', 'hostReturnCode', 'transId', 'settleId', 'xid', 'cavv', 'eci', 'mdStatus'];

    private const DATE = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D';
    private const TIME = '/^[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]+)?$/D';

    /**
     * Read the ORDERSTATUS text: "ORD_ID:x CHARGE_TYPE_CD:S ... AUTH_DTTM:2017-05-20 14:18:00.427 ...".
     *
     * Pairs are tab-separated; spaces are accepted too (values such as dates may contain spaces,
     * so a new pair only starts at a name made of capitals, digits and underscores). One forward
     * scan: the time grows linearly with the text's size.
     *
     * @return array<string, string>
     */
    public static function parseOrderStatusText(string $text): array
    {
        $pairs = [];
        if (preg_match_all('/(^|\s)([A-Z][A-Z0-9_]*):/', $text, $names, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return $pairs;
        }
        $count = count($names);
        foreach ($names as $index => $match) {
            $valueStart = $match[0][1] + strlen($match[0][0]);
            $valueEnd = $index + 1 < $count ? $names[$index + 1][0][1] : strlen($text);
            $pairs[$match[2][0]] = Values::trim(substr($text, $valueStart, $valueEnd - $valueStart));
        }

        return $pairs;
    }

    /**
     * Build a transaction from the status fields (Extra elements, ORDERSTATUS as fallback).
     *
     * @param array<string, string> $fields
     */
    public static function transactionFromStatusFields(array $fields): CMIOrderTransaction
    {
        return new CMIOrderTransaction(...self::transactionFields([
            'statusCode' => $fields['TRANS_STAT'] ?? null,
            'chargeType' => $fields['CHARGE_TYPE_CD'] ?? null,
            'originalAmount' => $fields['ORIG_TRANS_AMT'] ?? null,
            'capturedAmount' => $fields['CAPTURE_AMT'] ?? null,
            'authorizedAt' => $fields['AUTH_DTTM'] ?? null,
            'capturedAt' => $fields['CAPTURE_DTTM'] ?? null,
            'authCode' => $fields['AUTH_CODE'] ?? null,
            'hostRefNum' => $fields['HOST_REF_NUM'] ?? null,
            'hostReturnCode' => $fields['PROC_RET_CD'] ?? null,
            'transId' => $fields['TRANS_ID'] ?? null,
            'settleId' => $fields['SETTLEID'] ?? null,
            'xid' => $fields['XID_3D'] ?? null,
            'cavv' => $fields['CAVV_3D'] ?? null,
            'eci' => $fields['ECI_3D'] ?? null,
            'mdStatus' => $fields['MDSTATUS'] ?? null,
        ]));
    }

    /** Read one TRXn line of an order history. */
    public static function parseHistoryLine(string $line): CMIOrderHistoryEntry
    {
        $columns = self::historyColumns($line);

        return new CMIOrderHistoryEntry(
            ...self::transactionFields($columns),
            voidedAt: self::nonEmpty($columns['voidedAt'] ?? null),
            raw: $line,
        );
    }

    /**
     * The TRX1..TRXn lines of an order history, in order (by number, not by tag order).
     *
     * @param  array<string, string> $extra
     * @return list<string>
     */
    public static function historyLines(array $extra): array
    {
        $numbered = [];
        foreach ($extra as $key => $value) {
            if (preg_match('/^TRX([0-9]+)$/D', (string) $key, $match) === 1) {
                $numbered[] = [(int) $match[1], $value];
            }
        }
        usort($numbered, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_values(array_filter(
            array_map(static fn (array $item): string => $item[1], $numbered),
            static fn (string $value): bool => Values::trim($value) !== '',
        ));
    }

    /**
     * @param  array<string, string|null> $fields
     * @return array{status: OrderStatus, statusCode: string, chargeType: string, shipmentPossible: bool, transient: bool, originalAmount: ?string, capturedAmount: ?string, authorizedAt: ?string, capturedAt: ?string, authCode: ?string, hostRefNum: ?string, hostReturnCode: ?string, transId: ?string, settleId: ?string, xid: ?string, cavv: ?string, eci: ?string, mdStatus: ?string}
     */
    private static function transactionFields(array $fields): array
    {
        $statusCode = self::nonEmpty($fields['statusCode'] ?? null) ?? '';
        $chargeType = self::nonEmpty($fields['chargeType'] ?? null) ?? '';
        $status = OrderStatus::fromCodes($statusCode, $chargeType);

        return [
            'status' => $status,
            'statusCode' => $statusCode,
            'chargeType' => $chargeType,
            'shipmentPossible' => $status->shipmentPossible(),
            'transient' => $status->transient(),
            'originalAmount' => Amount::fromCents($fields['originalAmount'] ?? null),
            'capturedAmount' => Amount::fromCents($fields['capturedAmount'] ?? null),
            'authorizedAt' => self::nonEmpty($fields['authorizedAt'] ?? null),
            'capturedAt' => self::nonEmpty($fields['capturedAt'] ?? null),
            'authCode' => self::nonEmpty($fields['authCode'] ?? null),
            'hostRefNum' => self::nonEmpty($fields['hostRefNum'] ?? null),
            'hostReturnCode' => self::nonEmpty($fields['hostReturnCode'] ?? null),
            'transId' => self::nonEmpty($fields['transId'] ?? null),
            'settleId' => self::nonEmpty($fields['settleId'] ?? null),
            'xid' => self::nonEmpty($fields['xid'] ?? null),
            'cavv' => self::nonEmpty($fields['cavv'] ?? null),
            'eci' => self::nonEmpty($fields['eci'] ?? null),
            'mdStatus' => self::nonEmpty($fields['mdStatus'] ?? null),
        ];
    }

    /**
     * Split a TRXn line into its columns.
     *
     * CMI documents the line as tab-separated, with empty columns kept. Lines where the tabs were
     * turned into spaces are read too: dates ("2017-05-20 14:18:00.427") are joined back, and the
     * dates fill the authorized / captured / voided columns in turn.
     *
     * @return array<string, string>
     */
    private static function historyColumns(string $line): array
    {
        $columns = [];
        if (str_contains($line, "\t")) {
            foreach (explode("\t", $line) as $index => $value) {
                if ($index < count(self::HISTORY_COLUMNS)) {
                    $columns[self::HISTORY_COLUMNS[$index]] = Values::trim($value);
                }
            }

            return $columns;
        }

        $tokens = preg_split('/\s+/', Values::trim($line)) ?: [];
        $values = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if ($i + 1 < $count && preg_match(self::DATE, $tokens[$i]) === 1 && preg_match(self::TIME, $tokens[$i + 1]) === 1) {
                $values[] = $tokens[$i] . ' ' . $tokens[$i + 1];
                $i++;
            } else {
                $values[] = $tokens[$i];
            }
        }
        foreach (['chargeType', 'statusCode', 'originalAmount', 'capturedAmount'] as $index => $name) {
            if (isset($values[$index])) {
                $columns[$name] = $values[$index];
            }
        }
        $rest = array_slice($values, 4);
        foreach (['authorizedAt', 'capturedAt', 'voidedAt'] as $dateColumn) {
            if ($rest !== [] && preg_match(self::DATE, explode(' ', $rest[0])[0]) === 1) {
                $columns[$dateColumn] = array_shift($rest);
            } else {
                break;
            }
        }
        foreach (self::TAIL_COLUMNS as $index => $name) {
            if (isset($rest[$index])) {
                $columns[$name] = $rest[$index];
            }
        }

        return $columns;
    }

    private static function nonEmpty(?string $value): ?string
    {
        $text = $value === null ? '' : Values::trim($value);

        return $text === '' ? null : $text;
    }
}
