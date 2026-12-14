<?php
/**
 * Optional AI for the ProStock shop assistant (Google Gemini or OpenAI).
 *
 * The assistant works without any key (rule-based answers from live shop data). To let an AI word
 * the answers to open questions and product-description drafts:
 *   - set the environment variable GEMINI_API_KEY (or OPENAI_API_KEY) for the web server, or
 *   - on hosting without environment variables, create config/ai-secrets.php (it is in .gitignore):
 *         <?php return ['gemini_api_key' => '...'];   // or 'openai_api_key'
 * Optional: GEMINI_MODEL / OPENAI_MODEL to choose the model.
 *
 * Keys are never put in URLs, logs or replies. Failed calls are logged with the provider and the
 * HTTP status only, and the assistant falls back to its rule-based answer.
 */

function ai_chatbot_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $cfg = [
        'gemini_api_key' => trim((string) (getenv('GEMINI_API_KEY') ?: '')),
        'gemini_model'   => trim((string) (getenv('GEMINI_MODEL') ?: 'gemini-2.5-flash')),
        'openai_api_key' => trim((string) (getenv('OPENAI_API_KEY') ?: '')),
        'openai_model'   => trim((string) (getenv('OPENAI_MODEL') ?: 'gpt-4o-mini')),
    ];

    $secrets_file = __DIR__ . '/ai-secrets.php';
    if (is_file($secrets_file)) {
        $local = include $secrets_file;
        if (is_array($local)) {
            foreach ($cfg as $k => $v) {
                if ($v === '' && !empty($local[$k]) && is_string($local[$k])) {
                    $cfg[$k] = trim($local[$k]); // environment variables win over the file
                }
            }
        }
    }

    // Model names go into a URL / request body: allow only plain names like "gemini-2.5-flash"
    foreach (['gemini_model' => 'gemini-2.5-flash', 'openai_model' => 'gpt-4o-mini'] as $k => $default) {
        if (!preg_match('/^[A-Za-z0-9._\-]{1,64}$/', $cfg[$k])) {
            $cfg[$k] = $default;
        }
    }
    return $cfg;
}

function ai_chatbot_enabled(): bool
{
    $cfg = ai_chatbot_config();
    return function_exists('curl_init') && ($cfg['gemini_api_key'] !== '' || $cfg['openai_api_key'] !== '');
}

/**
 * Ask Gemini (or OpenAI when Gemini is not set or fails) with the role-scoped shop data in the
 * system prompt and the last few messages. Returns ['text' => ..., 'provider' => 'gemini'|'openai']
 * or null when no AI is available or the call failed.
 */
function ai_chatbot_complete(string $system_prompt, array $history, string $user_message): ?array
{
    if (!ai_chatbot_enabled()) {
        return null;
    }
    $cfg = ai_chatbot_config();
    $turns = ai_chatbot_turns($history, $user_message);

    if ($cfg['gemini_api_key'] !== '') {
        $res = ai_call_gemini($cfg['gemini_api_key'], $cfg['gemini_model'], $system_prompt, $turns);
        if ($res !== null) {
            return ['text' => $res, 'provider' => 'gemini'];
        }
    }
    if ($cfg['openai_api_key'] !== '') {
        $res = ai_call_openai($cfg['openai_api_key'], $cfg['openai_model'], $system_prompt, $turns);
        if ($res !== null) {
            return ['text' => $res, 'provider' => 'openai'];
        }
    }
    return null;
}

/**
 * Conversation for the AI: at most the last 8 earlier messages (500 characters each), starting with
 * a user message, alternating user / assistant, and ending with the new message.
 */
function ai_chatbot_turns(array $history, string $user_message): array
{
    $turns = [];
    foreach (array_slice($history, -8) as $turn) {
        if (!is_array($turn) || !is_string($turn['text'] ?? null)) {
            continue;
        }
        $text = trim(mb_substr($turn['text'], 0, 500));
        if ($text === '') {
            continue;
        }
        $role = (($turn['from'] ?? '') === 'user') ? 'user' : 'assistant';
        if ($turns && end($turns)['role'] === $role) {
            $turns[count($turns) - 1]['text'] .= "\n" . $text; // merge two messages in a row from the same side
        } else {
            $turns[] = ['role' => $role, 'text' => $text];
        }
    }
    while ($turns && $turns[0]['role'] !== 'user') {
        array_shift($turns);
    }
    if ($turns && end($turns)['role'] === 'user') {
        array_pop($turns); // the new message below takes its place
    }
    $turns[] = ['role' => 'user', 'text' => mb_substr($user_message, 0, 500)];
    return $turns;
}

/** POST JSON over HTTPS. Returns the decoded body, or null (logging only provider + status). */
function ai_chatbot_post(string $provider, string $url, array $headers, array $body): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
    curl_close($ch);

    if ($raw === false || $code < 200 || $code >= 300) {
        // No URL, key, request or response body in the log: only which provider and what kind of failure
        error_log('AI assistant: ' . $provider . ' request failed (' . ($errno ? 'curl error ' . $errno : 'HTTP ' . $code) . ')');
        return null;
    }
    $data = json_decode((string) $raw, true);
    return is_array($data) ? $data : null;
}

/** Plain text from the AI, trimmed to a sensible length. */
function ai_chatbot_clean(string $text): ?string
{
    $text = trim(strip_tags($text));
    if ($text === '') {
        return null;
    }
    return mb_strlen($text) > 2000 ? rtrim(mb_substr($text, 0, 2000)) . '…' : $text;
}

function ai_call_gemini(string $api_key, string $model, string $system_prompt, array $turns): ?string
{
    $contents = [];
    foreach ($turns as $t) {
        $contents[] = ['role' => $t['role'] === 'user' ? 'user' : 'model', 'parts' => [['text' => $t['text']]]];
    }
    $data = ai_chatbot_post('gemini',
        'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent',
        ['x-goog-api-key: ' . $api_key],
        [
            'systemInstruction' => ['parts' => [['text' => $system_prompt]]],
            'contents' => $contents,
            'generationConfig' => ['temperature' => 0.4, 'maxOutputTokens' => 450],
        ]);
    $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    return is_string($text) ? ai_chatbot_clean($text) : null;
}

function ai_call_openai(string $api_key, string $model, string $system_prompt, array $turns): ?string
{
    $messages = [['role' => 'system', 'content' => $system_prompt]];
    foreach ($turns as $t) {
        $messages[] = ['role' => $t['role'] === 'user' ? 'user' : 'assistant', 'content' => $t['text']];
    }
    $data = ai_chatbot_post('openai', 'https://api.openai.com/v1/chat/completions', ['Authorization: Bearer ' . $api_key], [
        'model' => $model,
        'messages' => $messages,
        'temperature' => 0.4,
        'max_tokens' => 450,
    ]);
    $text = $data['choices'][0]['message']['content'] ?? '';
    return is_string($text) ? ai_chatbot_clean($text) : null;
}
