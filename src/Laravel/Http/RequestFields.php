<?php

declare(strict_types=1);

namespace CMI\Laravel\Http;

use CMI\Standard\FormBody;
use Illuminate\Http\Request;

/**
 * The fields CMI sent, exactly as sent.
 *
 * The raw body is read rather than $request->input(): PHP renames fields such as EXTRA.TRXDATE
 * (EXTRA_TRXDATE), and Laravel's TrimStrings / ConvertEmptyStringsToNull middleware change the
 * values, either of which would break the HASH check.
 *
 * @internal
 */
final class RequestFields
{
    /** @return array<array-key, mixed> */
    public static function from(Request $request): array
    {
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            $query = $request->server->get('QUERY_STRING');

            return is_string($query) && $query !== '' ? FormBody::parse($query) : $request->query->all();
        }

        $content = $request->getContent();
        $type = strtolower((string) $request->headers->get('Content-Type', ''));
        if ($content !== '' && ($type === '' || str_contains($type, 'application/x-www-form-urlencoded'))) {
            return FormBody::parse($content);
        }

        // Multipart bodies, and requests built in tests without a raw body.
        return $request->request->all();
    }
}
