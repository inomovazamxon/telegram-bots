<?php
/*
 * Google Sheets jadvaliga qator qo'shish (service account orqali, kutubxonasiz).
 * Kerak: Google Cloud'dagi service account kalit fayli (JSON) va jadval
 * shu service account emailiga "Muharrir" sifatida ulashilgan bo'lishi.
 */
declare(strict_types=1);

function sheets_append(string $credentialsFile, string $sheetId, array $row): ?string
{
    $key = json_decode((string)@file_get_contents($credentialsFile), true);
    if (!is_array($key) || empty($key['private_key']) || empty($key['client_email'])) {
        return 'Kalit fayli topilmadi yoki noto\'g\'ri';
    }
    $token = sheets_token($key);
    if (!$token) {
        return 'Google kirish tokeni olinmadi';
    }
    $url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($sheetId)
        . '/values/A1:append?valueInputOption=USER_ENTERED&insertDataOption=INSERT_ROWS';
    [$code, $body] = sheets_http($url, json_encode(['values' => [$row]], JSON_UNESCAPED_UNICODE),
        ['Authorization: Bearer ' . $token, 'Content-Type: application/json']);
    return $code === 200 ? null : "Google Sheets xatosi $code: " . mb_substr((string)$body, 0, 200);
}

function sheets_token(array $key): ?string
{
    $b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $now = time();
    $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = $b64(json_encode([
        'iss' => $key['client_email'],
        'scope' => 'https://www.googleapis.com/auth/spreadsheets',
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
    ]));
    if (!openssl_sign("$head.$claims", $sig, $key['private_key'], OPENSSL_ALGO_SHA256)) {
        return null;
    }
    [$code, $body] = sheets_http('https://oauth2.googleapis.com/token', http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => "$head.$claims." . $b64($sig),
    ]), ['Content-Type: application/x-www-form-urlencoded']);
    return $code === 200 ? (json_decode($body, true)['access_token'] ?? null) : null;
}

function sheets_http(string $url, string $body, array $headers): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
    ]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $res];
}
