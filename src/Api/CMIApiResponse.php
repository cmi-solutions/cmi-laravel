<?php

declare(strict_types=1);

namespace CMI\Api;

/**
 * What every CMI API answer carries.
 */
abstract class CMIApiResponse
{
    /**
     * @param array<string, string> $fields every top-level element of the answer, as text
     * @param array<string, string> $extra  every child of <Extra>, as text
     */
    public function __construct(
        /** CMI's Response: "Approved", "Declined" or "Error". */
        public readonly string $response,
        /** CMI's ProcReturnCode: "00" approved, "99" gateway error, other values are bank codes. */
        public readonly string $procReturnCode,
        /** ErrMsg: the error text, or for queries "Record(s) found for ...". */
        public readonly ?string $message = null,
        /** Extra.ERRORCODE, when CMI sends one (e.g. "CORE-2008"). */
        public readonly ?string $errorCode = null,
        /** OrderId as answered by CMI. */
        public readonly ?string $orderId = null,
        public readonly array $fields = [],
        public readonly array $extra = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        $values = [];
        foreach (get_object_vars($this) as $name => $value) {
            $values[(string) $name] = $value;
        }
        unset($values['fields'], $values['extra']);

        return $values;
    }
}
