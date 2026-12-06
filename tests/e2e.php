<?php

/**
 * End to end against tests/mock-ehr.php: the setup wizard (setup key, password, connecting a
 * server, checking it is enabled, adding an address), patient sign-in from the app and from a
 * portal launch, every page, documents, the download and print view, and sign-out.
 *   php tests/e2e.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/healthsummary-e2e-' . getmypid();
mkdir($work . '/var', 0700, true);
$app = 'http://127.0.0.1:18390';
$ehr = 'http://127.0.0.1:18391';
$iss = "{$ehr}/fhir";
$alias = 'http://localhost:18391/fhir';

$servers = [];
$start = static function (string $address, string $docroot, ?string $router, array $env) use (&$servers, $work): void {
    $cmd = [PHP_BINARY, '-S', $address, '-t', $docroot];
    if ($router !== null) {
        $cmd[] = $router;
    }
    $servers[] = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', "{$work}/server.log", 'a']],
        $pipes, null, array_merge(getenv(), $env));
};
$start('127.0.0.1:18390', "{$root}/public", null, ['HEALTHSUMMARY_VAR' => "{$work}/var"]);
$start('0.0.0.0:18391', "{$root}/tests", "{$root}/tests/mock-ehr.php", ['MOCK_STATE_FILE' => "{$work}/ehr.json"]);
register_shutdown_function(static function () use (&$servers): void {
    foreach ($servers as $server) {
        proc_terminate($server);
    }
});
usleep(800000);

$count = 0;
$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $count, $failures;
    $count++;
    if (!$ok) {
        $failures++;
    }
    echo ($ok ? 'ok    ' : 'FAIL  ') . $name . ($ok || $detail === '' ? '' : "\n      " . substr($detail, 0, 900)) . "\n";
}

/** @return array{status: int, body: string, url: string, headers: string} */
function http(string $method, string $url, string $jar, ?array $form = null, bool $follow = true): array
{
    $ch = curl_init($url);
    // CURLOPT_POST, not CUSTOMREQUEST: a redirect after a POST must become a GET, as in a browser.
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar] + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form ?? [])] : []));
    $raw = (string)curl_exec($ch);
    $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $result = ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => substr($raw, 0, $size), 'body' => substr($raw, $size),
        'url' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL)];
    curl_close($ch);
    return $result;
}
$text = static fn(string $html): string => trim((string)preg_replace('~\s+~', ' ', html_entity_decode((string)preg_replace('~<[^>]+>~', ' ', (string)preg_replace('~<(script|style)\b.*?</\1>~is', '', $html)), ENT_QUOTES)));
$csrf = static fn(string $html): string => preg_match('~name="csrf" value="([0-9a-f]+)"~', $html, $m) === 1 ? $m[1] : '';
$ehrState = static fn(): array => json_decode((string)file_get_contents("{$work}/ehr.json"), true) ?: [];
$config = static fn(): array => json_decode((string)@file_get_contents("{$work}/var/config.json"), true) ?: [];

// --- a fresh install ---------------------------------------------------------------------------
$admin = "{$work}/admin.txt";
$r = http('GET', "{$app}/index.php", $admin);
check('a fresh install says it is not connected and links to setup', str_contains($r['body'], "isn't connected") && str_contains($r['body'], 'setup.php'));
$r = http('GET', "{$app}/setup.php", $admin);
check('setup asks for the setup key and writes it to var/', str_contains($r['body'], 'setup-key.txt') && is_file("{$work}/var/setup-key.txt"));
$key = trim((string)file_get_contents("{$work}/var/setup-key.txt"));
$r = http('POST', "{$app}/setup.php", $admin, ['csrf' => $csrf($r['body']), 'key' => 'WRONG-KEY', 'password' => 'correct horse battery', 'confirm' => 'correct horse battery']);
check('a wrong setup key is refused', str_contains($r['body'], 'setup key is not right') && !is_file("{$work}/var/config.json"));
$r = http('POST', "{$app}/setup.php", $admin, ['csrf' => $csrf($r['body']), 'key' => strtolower($key), 'password' => 'short', 'confirm' => 'short']);
check('a short password is refused', str_contains($r['body'], 'at least 12'));
$r = http('POST', "{$app}/setup.php", $admin, ['csrf' => $csrf($r['body']), 'key' => $key, 'password' => 'correct horse battery', 'confirm' => 'correct horse battery']);
clearstatcache(true, "{$work}/var/setup-key.txt");
check('claiming sets the password, saves the detected app address, deletes the key', str_contains($r['body'], 'Password set') && !is_file("{$work}/var/setup-key.txt")
    && ($config()['app_url'] ?? '') === $app && str_starts_with((string)($config()['admin_hash'] ?? ''), '$'), $text($r['body']));
$r = http('POST', "{$app}/setup.php", $admin, ['csrf' => 'wrong', 'action' => 'add', 'server' => $iss]);
check('an admin action without the CSRF token is refused', $r['status'] === 400);
$r = http('GET', "{$app}/setup.php", $admin);
$r = http('POST', "{$app}/setup.php", $admin, ['csrf' => $csrf($r['body']), 'action' => 'add', 'server' => $iss]);
$server = $config()['servers'][$iss] ?? [];
check('connecting registers and asks to enable in OpenEMR', str_contains($text($r['body']), "Registered with {$iss}") && isset($server['client_id'], $server['client_secret']), $text($r['body']));
$payload = end($ehrState()['clients'])['body'] ?? [];
check('registered as private with the launch URI and both launches', ($payload['application_type'] ?? '') === 'private'
    && ($payload['initiate_login_uri'] ?? '') === "{$app}/launch.php" && ($payload['redirect_uris'] ?? []) === ["{$app}/callback.php"]
    && str_contains(' ' . ($payload['scope'] ?? '') . ' ', ' launch ') && str_contains($payload['scope'] ?? '', 'launch/patient')
    && !str_contains($payload['scope'] ?? '', 'user/') && str_contains($payload['scope'] ?? '', 'patient/Observation.rs'), json_encode($payload));
check('scopes the server does not publish are listed', in_array('patient/Device.rs', $server['not_published'] ?? [], true));
$r = http('POST', "{$app}/setup.php", $admin, ['csrf' => $csrf($r['body']), 'action' => 'check', 'issuer' => $iss]);
check('check before enabling says it is not enabled', str_contains($text($r['body']), 'not enabled yet') && str_contains($r['body'], 'tag warn'), $text($r['body']));
http('GET', "{$ehr}/test/enable", "{$work}/x.txt");
$before = $config()['servers'][$iss]['registration_access_token'] ?? '';
$r = http('POST', "{$app}/setup.php", $admin, ['csrf' => $csrf($r['body']), 'action' => 'check', 'issuer' => $iss]);
check('check after enabling says enabled and keeps the rotated registration token', str_contains($text($r['body']), 'Registered and enabled')
    && ($config()['servers'][$iss]['registration_access_token'] ?? '') !== $before && ($config()['servers'][$iss]['registration_access_token'] ?? '') !== '');
$r = http('POST', "{$app}/setup.php", $admin, ['csrf' => $csrf($r['body']), 'action' => 'check', 'issuer' => $iss]);
check('a second check works with the rotated token', str_contains($text($r['body']), 'Registered and enabled'));

// --- patient sign-in from the app --------------------------------------------------------------
$jar = "{$work}/patient.txt";
$r = http('GET', "{$app}/index.php", $jar);
check('the sign-in page offers the connected practice', str_contains($r['body'], 'Sign in to 127.0.0.1'));
$r = http('GET', "{$app}/launch.php?" . http_build_query(['iss' => $iss]), $jar);
$page = $text($r['body']);
check('signing in lands on the summary', $r['status'] === 200 && str_contains($r['url'], '/index.php') && str_contains($page, 'Ada Lovelace'), $r['url'] . ' ' . $page);
$authorize = implode("\n", preg_grep('~^GET /oauth/authorize~', $ehrState()['log']) ?: []);
check('an app sign-in asks for launch/patient, not launch, with PKCE', str_contains($authorize, 'launch%2Fpatient') && !str_contains($authorize, 'scope=openid%20fhirUser%20launch%20') && str_contains($authorize, 'code_challenge_method=S256'), $authorize);
check('patient bar: born, age, sex, record number', str_contains($page, 'Born Dec 10, 1980') && str_contains($page, 'Female') && str_contains($page, 'Record MRN-1001'));
check('allergies: active with reaction and high risk; resolved left out', str_contains($page, 'Penicillin High risk Hives Moderate') && !str_contains($page, 'Latex'), $page);
check('upcoming appointment with the clinician, not the patient, and not past ones', str_contains($page, 'Follow-up Dr. Grace Hopper') && substr_count($page, 'Follow-up') === 1);
check('health problems: active ones, with a link to past', str_contains($page, 'Essential hypertension') && !str_contains($page, 'Ankle sprain') && str_contains($page, 'Past problems'));
check('medicines: prescription with prescriber and refills, list entry marked, past one left out', str_contains($page, 'Lisinopril 10 mg tablet One tablet daily Aug 2, 2026 by Dr. Grace Hopper 2')
    && str_contains($page, 'Vitamin D 1000 IU on your list') && !str_contains($page, 'Amoxicillin'), $page);
check('vital signs: latest blood pressure and weight, with trend lines', str_contains($page, 'Blood pressure 124/80 mmHg') && str_contains($page, 'Weight 162 lb')
    && substr_count($r['body'], '<svg class="spark"') >= 2);
check('test results: flagged glucose first with its range; the second page was read', str_contains($page, 'Glucose 128 mg/dL High 70–99 mg/dL')
    && str_contains($page, 'Hemoglobin 13.9 g/dL') && strpos($page, 'Glucose') < strpos($page, 'Hemoglobin')
    && (bool)preg_grep('~category=laboratory&page=2~', $ehrState()['log']), $page);
check('immunizations, visits, care team with primary care, goals and care plan', str_contains($page, 'Influenza, seasonal') && str_contains($page, 'Office visit: Blood pressure check')
    && str_contains($page, 'Dr. Grace Hopper Primary care') && str_contains($page, 'Nurse Florence Nurse') && str_contains($page, 'Blood pressure under 130/80')
    && str_contains($page, 'Hypertension plan') && str_contains($page, 'Walk 30 minutes a day'));
check('a section not granted says why while the rest show', str_contains($page, "Insurance You didn't allow the app to see this"));
check('social history and contact details', str_contains($page, 'Tobacco smoking status Never smoker') && str_contains($page, 'ada@example.invalid') && str_contains($page, 'Preferred language English'));
check('strict CSP, no inline script or style', str_contains($r['headers'], "script-src 'self'") && !preg_match('~<script(?![^>]*src=)~', $r['body']) && !str_contains($r['body'], 'style='));
$logged = count($ehrState()['log']);
http('GET', "{$app}/index.php", $jar);
check('moving around uses the cached summary', count($ehrState()['log']) === $logged);
http('GET', "{$app}/index.php?refresh=1", $jar);
check('refresh reads the record again', count($ehrState()['log']) > $logged);

// --- detail pages, documents, download, print --------------------------------------------------
$page = $text(http('GET', "{$app}/section.php?s=labs", $jar)['body']);
check('lab results page: each test with its history and the report', str_contains($page, 'Glucose') && substr_count($page, 'mg/dL High') === 1
    && str_contains($page, '92 mg/dL') && str_contains($page, 'Basic metabolic panel') && str_contains($page, 'Glucose mildly high.'), $page);
$page = $text(http('GET', "{$app}/section.php?s=vitals", $jar)['body']);
check('vital signs page: every reading', substr_count($page, 'mmHg') === 3 && str_contains($page, '168 lb'));
$visits = http('GET', "{$app}/section.php?s=visits", $jar);
check('visits page: the visit with its note, and all documents', str_contains($text($visits['body']), 'Office visit: Blood pressure check Dr. Grace Hopper, Main Clinic Visit note')
    && str_contains($visits['body'], 'document.php?id=d1') && str_contains($visits['body'], 'document.php?id=d3'), $text($visits['body']));
$page = $text(http('GET', "{$app}/section.php?s=history", $jar)['body']);
check('history page: past problems and medicines, procedures', str_contains($page, 'Ankle sprain') && str_contains($page, 'Amoxicillin 500 mg') && str_contains($page, 'Colonoscopy'));
$page = $text(http('GET', "{$app}/document.php?id=d1", $jar)['body']);
check('a plain-text note is shown', str_contains($page, 'BP improving.') && str_contains($page, 'Continue lisinopril.'));
$doc = http('GET', "{$app}/document.php?id=d3", $jar);
check('an HTML note is shown as text, never rendered', str_contains($text($doc['body']), 'Discharge') && str_contains($doc['body'], 'Rest') && !str_contains($doc['body'], '<script>alert'));
$page = $text(http('GET', "{$app}/document.php?id=d2", $jar)['body']);
check('a document stored on another server is not fetched', str_contains($page, 'could not be opened'));
check('a document not in the record is refused', http('GET', "{$app}/document.php?id=nope", $jar)['status'] === 404);
$download = http('GET', "{$app}/download.php", $jar);
$bundle = json_decode($download['body'], true);
check('download: a FHIR collection bundle as an attachment', str_contains($download['headers'], 'application/fhir+json') && str_contains($download['headers'], 'attachment;')
    && ($bundle['type'] ?? '') === 'collection' && count($bundle['entry'] ?? []) > 20);
$print = $text(http('GET', "{$app}/index.php?print=1", $jar)['body']);
check('print view includes the history and every lab result', str_contains($print, 'Past health problems') && str_contains($print, 'Results by test') && str_contains($print, 'Printed'));

// --- a portal launch from another address ------------------------------------------------------
$portal = "{$work}/portal.txt";
$r = http('GET', "{$app}/launch.php?" . http_build_query(['iss' => $alias, 'launch' => 'Lportal']), $portal);
check('a launch from an unknown address is refused and noted', $r['status'] === 400 && str_contains($text($r['body']), "isn't set up for")
    && isset(json_decode((string)file_get_contents("{$work}/var/unknown-issuers.json"), true)[$alias]));
$r = http('GET', "{$app}/setup.php", $admin);
check('setup offers to add the address a launch came from', str_contains($text($r['body']), 'A launch came from an address') && str_contains($r['body'], h_($alias)));
$r = http('POST', "{$app}/setup.php", $admin, ['csrf' => $csrf($r['body']), 'action' => 'alias', 'issuer' => $iss, 'alias' => $alias]);
check('adding it maps it to the registration', str_contains($text($r['body']), "Launches from {$alias} now use") && in_array($alias, $config()['servers'][$iss]['aliases'] ?? [], true)
    && !str_contains($text($r['body']), 'A launch came from'));
$r = http('GET', "{$app}/launch.php?" . http_build_query(['iss' => $alias, 'launch' => 'Lportal']), $portal);
$authorize = implode("\n", array_slice(preg_grep('~^GET /oauth/authorize~', $ehrState()['log']) ?: [], -1));
check('the portal launch now works, asking for launch with the launch token', str_contains($text($r['body']), 'Ada Lovelace') && str_contains($authorize, 'launch=Lportal')
    && str_contains($authorize, 'scope=openid%20fhirUser%20launch%20') && !str_contains($authorize, 'launch%2Fpatient')
    && str_contains($text($r['body']), 'opened from your patient portal'), $authorize);

// --- sign-out, admin sign-in -------------------------------------------------------------------
$home = http('GET', "{$app}/index.php", $jar);
$r = http('POST', "{$app}/signout.php", $jar, ['csrf' => $csrf($home['body'])]);
check('sign out returns to the sign-in page', str_contains($r['body'], 'You are signed out'));
$r = http('GET', "{$app}/section.php?s=labs", $jar);
check('after sign-out the pages ask to sign in again', str_contains($r['url'], 'index.php?expired=1') && str_contains($r['body'], 'sign-in has ended'));
$fresh = "{$work}/stranger.txt";
$r = http('GET', "{$app}/setup.php", $fresh);
check('setup needs the administrator password once claimed', str_contains($r['body'], 'Administrator password') && !str_contains($r['body'], 'setup-key'));
$r = http('POST', "{$app}/setup.php", $fresh, ['csrf' => $csrf($r['body']), 'action' => 'signin', 'password' => 'wrong password here']);
check('a wrong administrator password is refused', str_contains($r['body'], 'password is not right'));
$r = http('POST', "{$app}/setup.php", $fresh, ['csrf' => $csrf($r['body']), 'action' => 'signin', 'password' => 'correct horse battery']);
check('the right password opens administration', str_contains($r['body'], 'Your OpenEMR servers'));

// --- files the web must never serve -------------------------------------------------------------
check('var/ is outside the web root', http('GET', "{$app}/../var/config.json", $fresh)['status'] !== 200 || !str_contains(http('GET', "{$app}/../var/config.json", $fresh)['body'], 'admin_hash'));
$log = is_file("{$work}/server.log") ? (string)file_get_contents("{$work}/server.log") : '';
check('no PHP warnings or errors', !preg_match('~PHP (Warning|Notice|Fatal|Deprecated)~', $log), $log);

function h_(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES);
}

echo ($failures === 0 ? 'OK' : 'FAILED') . " ({$count} checks, {$failures} failures)\n";
exit($failures === 0 ? 0 : 1);
