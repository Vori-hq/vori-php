<?php
// A tiny web server for run.php: `php fake.php FOLDER`. It answers with FOLDER/answers.json, in order, and logs each request to FOLDER/seen.
[, $folder] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents("$folder/port.tmp", substr(strrchr(stream_socket_get_name($server, false), ':'), 1));
rename("$folder/port.tmp", "$folder/port");
while (true) {
    $client = @stream_socket_accept($server, 60);
    if (!$client) exit; // the tests are gone
    $request = '';
    while (strpos($request, "\r\n\r\n") === false && !feof($client)) $request .= fread($client, 8192);
    if ($request === '') continue;
    [$head, $body] = explode("\r\n\r\n", $request, 2);
    $length = preg_match('/^content-length: (\d+)/mi', $head, $m) ? (int) $m[1] : 0;
    while (strlen($body) < $length) $body .= fread($client, 8192);
    file_put_contents("$folder/seen", json_encode([$head, $body, microtime(true)]) . "\n", FILE_APPEND);
    $answers = json_decode(file_get_contents("$folder/answers.json"), true);
    [$status, $headers, $answer] = array_shift($answers) + [500, [], ''];
    file_put_contents("$folder/answers.json", json_encode($answers));
    if ($status === 'slow') usleep(600000);
    if (is_int($status)) {
        $answer = is_string($answer) ? $answer : json_encode((object) $answer);
        $lines = "HTTP/1.1 $status X\r\nContent-Length: " . strlen($answer) . "\r\nConnection: close\r\n";
        foreach ($headers as $name => $value) $lines .= "$name: $value\r\n";
        fwrite($client, "$lines\r\n$answer");
    }
    fclose($client);
}
