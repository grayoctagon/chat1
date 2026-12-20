<?php
declare(strict_types=1);

// Standalone example: php examples/memory.php. Never reads or writes account data.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// A title should convey the main fact on its own. A full sentence is fine.
// End it with the most useful search terms in parentheses.
$memories = [
    [
        'id' => 'f2a4d8c0b763451e9f081a6b27dc539e',
        'title' => 'Garten: Nora zieht auf ihrem Ostbalkon Küchenkräuter im Halbschatten (Balkongarten Petersilie Schnittlauch Minze)',
        'content' => 'Der Balkon bekommt nur bis etwa zehn Uhr direkte Sonne. Petersilie und Schnittlauch wachsen zusammen in einem 60 cm langen Kasten. Die Minze steht in einem eigenen Topf, weil sie sich sonst zu stark ausbreitet. Bei Pflanzvorschlägen für Nora berücksichtigen, dass sie die Kästen nur von der Balkonseite aus gießen kann.',
    ],
];

// Both memory_list and its chat-start alias return IDs and titles, never full records.
$list = array_map(static fn(array $item): array => ['id' => $item['id'], 'title' => $item['title']], $memories);
echo json_encode($list, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
