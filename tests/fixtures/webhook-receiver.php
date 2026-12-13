<?php

declare(strict_types=1);

/**
 * Copyright 2026 codaipro — Lucky Yaduvanshi (https://luckyyaduvanshi.in)
 * Original source: https://github.com/Luckyyaduvanshiofficial/php-s3
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
$address = stream_socket_get_name($server, false);
echo $address . "\n";
flush();
$count = (int) ($argv[1] ?? 1);
$status = (int) ($argv[2] ?? 202);
$requests = [];
for ($i = 0; $i < $count; $i++) {
    $client = stream_socket_accept($server, 10);
    if ($client === false) {
        exit(1);
    }
    stream_set_timeout($client, 10);
    $headers = '';
    while (($line = fgets($client)) !== false && $line !== "\r\n") {
        $headers .= $line;
    }
    preg_match('/Content-Length: (\d+)/i', $headers, $match);
    $length = (int) ($match[1] ?? 0);
    $body = '';
    while (strlen($body) < $length && ($chunk = fread($client, $length - strlen($body))) !== false && $chunk !== '') {
        $body .= $chunk;
    }
    $requests[] = ['headers' => $headers, 'body' => json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
    $location = $status === 302 ? 'Location: http://' . $address . "/redirected\r\n" : '';
    fwrite($client, "HTTP/1.1 {$status} Response\r\n{$location}Content-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($client);
}
if ($status === 302) {
    $followed = @stream_socket_accept($server, 1);
    if ($followed !== false) {
        fclose($followed);
        exit(1);
    }
}
fclose($server);
echo json_encode($requests, JSON_THROW_ON_ERROR);
