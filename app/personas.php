<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

function promptInput(): string
{
    return trim(str_replace(["\r\n", "\r"], "\n", field('system_prompt', 48000)));
}

function agentSystemPrompt(array $agent, array $personas): string
{
    $personaId = $agent['persona_id'] ?? '';
    if ($personaId !== '') {
        return trim($personas[$personaId]['system_prompt'] ?? '');
    }
    return trim($agent['system_prompt'] ?? '');
}

function personaInput(): array
{
    $persona = [
        'id' => field('persona_id', 32),
        'name' => trim(field('name', 320)),
        'description' => trim(field('description', 2000)),
        'system_prompt' => promptInput(),
    ];
    if (isset($_POST['tools_present'])) {
        $tools = $_POST['tools'] ?? [];
        if (!is_array($tools) || !array_is_list($tools)) {
            throw new Problem('Ungültige Tool-Auswahl.', 422);
        }
        $catalog = toolCatalog();
        foreach ($tools as $name) {
            if (!is_string($name) || !isset($catalog[$name])) {
                throw new Problem('Unbekanntes Tool.', 422);
            }
        }
        $persona['tools'] = array_values(array_unique($tools));
    }
    return $persona;
}

function savePersona(string $user, array $persona): void
{
    if (!preg_match('/\A[^\p{Cc}]{1,80}\z/u', $persona['name']) || !preg_match('/\S/u', $persona['name'])) {
        throw new Problem('Bitte einen Namen mit 1 bis 80 Zeichen eingeben.', 422);
    }
    updateUserSettings($user, static function (array &$settings) use ($persona): void {
        $ids = array_column($settings['personas'] ?? [], 'id');
        $index = array_search($persona['id'], $ids, true);
        // Preserve the choice when editing from a tab opened before tool support.
        if (!isset($persona['tools']) && $index !== false) {
            $persona['tools'] = $settings['personas'][$index]['tools'] ?? [];
        }
        if (empty($persona['tools'])) {
            unset($persona['tools']);
        }
        if ($persona['id'] === 'new') {
            do {
                $persona['id'] = bin2hex(random_bytes(16));
            } while (in_array($persona['id'], $ids, true));
            $settings['personas'][] = $persona;
            return;
        }
        if ($index === false) {
            throw new Problem('Persona nicht gefunden.', 404);
        }
        $settings['personas'][$index] = $persona;
    });
}

function deletePersona(string $user, string $id): void
{
    updateUserSettings($user, static function (array &$settings) use ($id): void {
        $index = array_search($id, array_column($settings['personas'] ?? [], 'id'), true);
        if ($index === false) {
            throw new Problem('Persona nicht gefunden.', 404);
        }
        array_splice($settings['personas'], $index, 1);
        foreach ($settings['agents'] ?? [] as $key => $agent) {
            if (($agent['persona_id'] ?? null) === $id) {
                $settings['agents'][$key]['persona_id'] = null;
            }
        }
    });
}
