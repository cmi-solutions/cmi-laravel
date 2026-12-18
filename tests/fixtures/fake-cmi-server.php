<?php

// A fake CMI XML API for the transport tests, run with: php -S 127.0.0.1:PORT fake-cmi-server.php

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

switch ($path) {
    case '/ready':
        echo 'ready';
        break;

    case '/api':
        // Echo what was received, so the test can check the request.
        $xml = $_POST['DATA'] ?? '';
        $type = preg_match('#<Type>([^<]*)</Type>#', $xml, $m) ? $m[1] : 'none';
        $hasPassword = str_contains($xml, '<Password>S3cret-API-Passw0rd!</Password>') ? 'yes' : 'no';
        header('Content-Type: text/xml; charset=UTF-8');
        echo "<CC5Response><OrderId>ORDER-1</OrderId><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode>"
            . "<ErrMsg>type={$type} password={$hasPassword} method={$_SERVER['REQUEST_METHOD']}</ErrMsg><Extra/></CC5Response>";
        break;

    case '/latin1':
        header('Content-Type: text/xml; charset=ISO-8859-1');
        echo "<CC5Response><Response>Error</Response><ProcReturnCode>99</ProcReturnCode><ErrMsg>D\xE9clin\xE9</ErrMsg></CC5Response>";
        break;

    case '/slow':
        sleep(3);
        echo '<CC5Response/>';
        break;

    case '/redirect':
        header('Location: /api', true, 302);
        break;

    case '/big':
        header('Content-Type: text/xml');
        echo str_repeat('x', 2 * 1024 * 1024);
        break;

    default:
        http_response_code(404);
}
