<?php

/**
 * Unit tests that need no OJS database: the Scriptvise API client (with a mocked HTTP layer), webhook signatures,
 * PKCE and the Word word-count estimate. Uses Guzzle from an OJS installation's vendor folder.
 *
 *   php tests/unit/run.php <path to an OJS install, e.g. .local-ojs/ojs34>
 */

$ojs = rtrim($argv[1] ?? __DIR__ . '/../../.local-ojs/ojs34', '/\\');
require $ojs . '/lib/pkp/lib/vendor/autoload.php';

if (!function_exists('__')) {
    function __($key, $params = [])
    {
        return $key;
    }
}
spl_autoload_register(function ($class) {
    $prefix = 'APP\\plugins\\generic\\scriptvise\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../../scriptvise/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use APP\plugins\generic\scriptvise\classes\ScriptviseClient;
use APP\plugins\generic\scriptvise\classes\ScriptviseException;
use APP\plugins\generic\scriptvise\classes\WordCounter;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

$pass = 0;
$fail = 0;
function check(bool $ok, string $what): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . PHP_EOL;
}

/** A client whose HTTP answers are $responses; $history receives the requests sent. */
function client(array $responses, ?array &$history = []): ScriptviseClient
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    return new ScriptviseClient('https://scriptvise-test.vercel.app', 'svc_test_0123456789abcdef', 'svs_secret_value', new Client(['handler' => $stack]));
}
function json(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}

// --- webhook signatures
$secret = 'svw_test';
$now = 1795580000;
$payload = '{"type":"check.updated","id":"x"}';
$sig = hash_hmac('sha256', $now . '.' . $payload, $secret);
check(ScriptviseClient::verifySignature($payload, $sig, (string) $now, $secret, $now), 'valid signature accepted');
check(!ScriptviseClient::verifySignature($payload . ' ', $sig, (string) $now, $secret, $now), 'changed body refused');
check(!ScriptviseClient::verifySignature($payload, $sig, (string) $now, 'other', $now), 'other secret refused');
check(!ScriptviseClient::verifySignature($payload, $sig, (string) $now, $secret, $now + 301), 'older than 5 minutes refused');
check(!ScriptviseClient::verifySignature($payload, $sig, (string) $now, '', $now), 'no secret configured refused');
check(!ScriptviseClient::verifySignature($payload, strtoupper($sig), (string) $now, $secret, $now), 'malformed signature refused');

// --- PKCE and authorize URL
$p = ScriptviseClient::pkcePair();
check(preg_match('/^[A-Za-z0-9_-]{43,128}$/', $p['verifier']) === 1, 'PKCE verifier is 43–128 URL-safe characters');
check($p['challenge'] === rtrim(strtr(base64_encode(hash('sha256', $p['verifier'], true)), '+/', '-_'), '='), 'PKCE challenge is S256 of the verifier');
$u = client([])->authorizeUrl('https://ojs.example/index.php/index/scriptvise/callback', '1.state', $p['challenge']);
parse_str(parse_url($u, PHP_URL_QUERY), $q);
check(str_starts_with($u, 'https://scriptvise-test.vercel.app/oauth/authorize?') && $q['code_challenge_method'] === 'S256' && $q['response_type'] === 'code'
    && $q['scope'] === 'organization:checks organization:billing:read', 'authorize URL has code + PKCE S256 + both scopes');
try {
    new ScriptviseClient('http://insecure', 'a', 'b', new Client());
    check(false, 'http:// base refused');
} catch (ScriptviseException $e) {
    check(true, 'http:// base refused');
}

// --- API calls and error mapping
$history = [];
$c = client([json(201, ['quote_id' => 'q1', 'amount' => '9.99', 'currency' => 'USD', 'word_limit' => 5000])], $history);
$q = $c->quote('sva_token_aaaaaaaaaaaaaaaaaaaa', 'plagiarism', 'paper.docx', str_repeat('a', 64), 1234, 1208);
$sent = json_decode((string) $history[0]['request']->getBody(), true);
check($q['amount'] === '9.99' && $sent['file']['words'] === 1208 && !isset($sent['file']['word_count_rule']), 'quote sends the estimate without claiming the rule id');
check($history[0]['request']->getHeaderLine('Authorization') === 'Bearer sva_token_aaaaaaaaaaaaaaaaaaaa', 'bearer token sent');
check(($history[0]['options']['allow_redirects'] ?? null) === false, 'redirects are not followed');

$history = [];
$c = client([json(201, ['id' => 'c1', 'status' => 'queued'])], $history);
$c->submit('tok', ['quoteId' => 'q1', 'service' => 'plagiarism', 'sha256' => str_repeat('b', 64), 'externalRef' => 'ref-1', 'confirmedAmount' => '9.99',
    'confirmedCurrency' => 'USD', 'authorPermission' => false, 'contents' => 'PDFDATA', 'fileName' => 'p.pdf', 'mimeType' => 'application/pdf', 'idempotencyKey' => 'ojs-key-123']);
$req = $history[0]['request'];
$body = (string) $req->getBody();
check($req->getHeaderLine('Idempotency-Key') === 'ojs-key-123', 'submit sends the Idempotency-Key');
check(str_contains($body, 'name="confirmed_amount"') && str_contains($body, "9.99") && str_contains($body, 'name="metadata[easquare_check_id]"'), 'submit sends confirmed price and the reference');
check(!str_contains($body, 'author_permission'), 'no author permission claimed for plagiarism');

$cases = [
    [json(401, ['error' => 'unauthorized', 'message' => 'x']), 'auth', '401 → reconnect needed'],
    [json(400, ['error' => 'invalid_grant', 'error_description' => 'x']), 'auth', 'invalid_grant → reconnect needed'],
    [json(401, ['error' => 'invalid_client', 'error_description' => 'x']), 'auth', 'invalid_client → check settings'],
    [json(503, ['error' => 'server_error', 'message' => 'x']), 'retry', '5xx → retry later'],
    [json(429, ['error' => 'rate_limited', 'message' => 'x']), 'retry', '429 → retry later'],
];
foreach ($cases as [$response, $kind, $what]) {
    try {
        client([$response])->check('tok', 'id');
        check(false, $what);
    } catch (ScriptviseException $e) {
        check($kind === 'auth' ? $e->isAuth() : $e->isRetry(), $what);
    }
}
try {
    client([json(422, ['error' => 'words_exceed_quote', 'message' => 'This manuscript has 6,024 words; …', 'words' => 6024, 'word_limit' => 5000])])->check('tok', 'id');
} catch (ScriptviseException $e) {
    check($e->errorCode() === 'words_exceed_quote' && $e->extra('words') === 6024 && str_starts_with($e->getMessage(), 'This manuscript has'), 'words_exceed_quote keeps Scriptvise\'s count and editor message');
}
try {
    client([json(400, ['error' => 'invalid_request', 'message' => 'token sva_abcdefghijklmnopqrstu and svs_secret_value leaked'])])->check('tok', 'id');
} catch (ScriptviseException $e) {
    check(!str_contains($e->getMessage(), 'sva_abc') && !str_contains($e->getMessage(), 'svs_secret_value'), 'tokens and secrets are redacted from messages');
}
try {
    client([new Response(200, ['Scriptvise-Report-SHA256' => str_repeat('0', 64)], '%PDF-1.4 x')])->report('tok', 'id');
    check(false, 'report with the wrong SHA-256 is refused');
} catch (ScriptviseException $e) {
    check($e->isRetry(), 'report with the wrong SHA-256 is refused');
}
$pdf = '%PDF-1.4 report';
$r = client([new Response(200, ['Scriptvise-Report-SHA256' => hash('sha256', $pdf)], $pdf)])->report('tok', 'id');
check($r['body'] === $pdf, 'report with the right SHA-256 is returned');

// --- Word estimate
$xml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
    . '<w:p><w:r><w:t>Hello</w:t></w:r><w:r><w:t xml:space="preserve"> world, </w:t></w:r><w:r><w:t>again</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Two</w:t><w:tab/><w:t>words</w:t><w:br/><w:t>three</w:t></w:r></w:p>'
    . '<w:p><w:del><w:r><w:delText>deleted words</w:delText></w:r></w:del><w:r><w:t>kept</w:t></w:r></w:p>'
    . '</w:body></w:document>';
check(WordCounter::countDocumentXml($xml) === 7, 'Word estimate: runs joined, tabs/breaks split, deleted text ignored (7 words)');
check(WordCounter::estimate('not a zip', 'paper.docx') === null, 'unreadable .docx gives no estimate');
check(WordCounter::estimate('%PDF', 'paper.pdf') === null, 'PDFs are not estimated');

// --- report download: passing faults are retried (after 1 and 3 seconds), others are not
/** A connection that answers every call with $client (no OJS settings or tokens needed). */
function connectionWith(ScriptviseClient $client): \APP\plugins\generic\scriptvise\classes\Connection
{
    return new class ($client) extends \APP\plugins\generic\scriptvise\classes\Connection {
        public function __construct(private ScriptviseClient $c)
        {
            $this->contextId = 1;
        }
        public function call(callable $fn): mixed
        {
            return $fn($this->c, 'token');
        }
    };
}
$pdf = "%PDF-1.4 fictional report\n";
$row = (object) ['status' => 'completed', 'scriptvise_check_id' => '00000000-0000-4000-8000-000000000001', 'scriptvise_check_row_id' => 1];
$history = [];
$service = new \APP\plugins\generic\scriptvise\classes\CheckService(connectionWith(client([
    new \GuzzleHttp\Exception\ConnectException('connection refused', new \GuzzleHttp\Psr7\Request('GET', 'https://scriptvise-test.vercel.app/')),
    json(503, ['error' => 'server_error', 'message' => 'Please retry.']),
    new Response(200, ['Content-Type' => 'application/pdf', 'Scriptvise-Report-SHA256' => hash('sha256', $pdf)], $pdf),
], $history)));
$t0 = microtime(true);
$got = $service->report($row);
check($got['body'] === $pdf && count($history) === 3, 'report download: not reachable, then 503, then the PDF on the third try');
check(microtime(true) - $t0 >= 3.9, 'report download: waits 1 and 3 seconds between tries');
$history = [];
$service = new \APP\plugins\generic\scriptvise\classes\CheckService(connectionWith(client([
    json(409, ['error' => 'report_not_ready', 'message' => 'The report is not ready yet.']),
    new Response(200, ['Content-Type' => 'application/pdf', 'Scriptvise-Report-SHA256' => hash('sha256', $pdf)], $pdf),
], $history)));
check($service->report($row)['body'] === $pdf && count($history) === 2, 'report download: report_not_ready is retried');
$history = [];
$service = new \APP\plugins\generic\scriptvise\classes\CheckService(connectionWith(client([
    json(404, ['error' => 'not_found', 'message' => 'Check not found.']),
    json(404, ['error' => 'not_found', 'message' => 'Check not found.']),
], $history)));
try {
    $service->report($row);
    check(false, 'report download: 404 is not retried');
} catch (ScriptviseException $e) {
    check(count($history) === 1 && ($e->info['status'] ?? 0) === 404, 'report download: 404 is not retried (one request, plain message)');
}
$history = [];
$service = new \APP\plugins\generic\scriptvise\classes\CheckService(connectionWith(client(array_fill(0, 3, json(502, ['error' => 'server_error', 'message' => 'Please retry.'])), $history)));
try {
    $service->report($row);
    check(false, 'report download: gives up after three tries');
} catch (ScriptviseException $e) {
    check(count($history) === 3 && $e->isRetry(), 'report download: gives up after three tries with a "try again" message');
}

echo PHP_EOL . "$pass passed, $fail failed" . PHP_EOL;
exit($fail ? 1 : 0);
