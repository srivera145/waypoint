<?php

// php -S router for LookAheadConcurrencyTest: a fake NWS or a fake TomTom on 127.0.0.1, so the
// real curl client is tested against real sockets without leaving the machine.
//   FIXTURE_MODE=hang      holds every request for 10 s (a service that has stopped answering)
//   FIXTURE_MODE=notfound  answers 404 at once (NWS's answer for a point outside its area)
//   FIXTURE_MODE=tomtom    answers tests/fixtures/tomtom-w200s-closure.json after 200 ms
//   FIXTURE_LOG            a file each request's arrival (microtime, path) is appended to

$log = getenv('FIXTURE_LOG');

if (is_string($log) && $log !== '') {
    file_put_contents($log, sprintf("%.4f %s\n", microtime(true), parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)), FILE_APPEND);
}

switch (getenv('FIXTURE_MODE')) {
    case 'hang':
        sleep(10);
        http_response_code(503);
        break;
    case 'notfound':
        http_response_code(404);
        header('Content-Type: application/geo+json');
        echo '{"status": 404, "title": "Data Unavailable For Requested Point"}';
        break;
    case 'tomtom':
        usleep(200000);
        header('Content-Type: application/json');
        readfile(dirname(__DIR__) . '/fixtures/tomtom-w200s-closure.json');
        break;
    default:
        http_response_code(500);
}

return true;
