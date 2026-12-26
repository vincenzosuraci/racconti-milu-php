<?php
// ==========================================
// BACKEND PHP (API & LOGICA DI SCRAPING)
// ==========================================
session_start();

// Credenziali di accesso: lette da config.php (escluso da git, vedi config.example.php).
// La password è memorizzata come hash generato con password_hash().
$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('Configurazione mancante: copia config.example.php in config.php e imposta le credenziali.');
}
$config = require $configFile;
if (empty($config['username']) || empty($config['password_hash'])) {
    http_response_code(500);
    exit('Configurazione non valida: username e password_hash sono obbligatori in config.php.');
}

// Logout
if (isset($_GET['logout'])) {
    unset($_SESSION['logged_in']);
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// Login
$loginError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['username'], $_POST['password'])) {
    $userOk = hash_equals((string)$config['username'], (string)$_POST['username']);
    $passOk = password_verify((string)$_POST['password'], (string)$config['password_hash']);
    if ($userOk && $passOk) {
        $_SESSION['logged_in'] = true;
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }
    $loginError = 'Username o password non validi.';
}

// Blocca l'accesso (pagina e API) se non autenticato
if (empty($_SESSION['logged_in'])) {
    if (isset($_GET['api'])) {
        header('Content-Type: application/json');
        http_response_code(401);
        echo json_encode(['error' => 'Non autenticato']);
        exit;
    }
    ?>
    <!DOCTYPE html>
    <html lang="it">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Login - Racconti Erotici</title>
        <style>
            body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f4f4f9; color: #333; display: flex; align-items: center; justify-content: center; height: 100vh; margin: 0; }
            .login-box { background: #fff; padding: 30px 35px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); width: 300px; }
            .login-box h2 { margin-top: 0; text-align: center; color: #d63384; }
            .login-box input { width: 100%; box-sizing: border-box; padding: 10px; margin-bottom: 12px; border: 1px solid #ddd; border-radius: 5px; }
            .login-box button { width: 100%; padding: 10px; border: none; border-radius: 5px; background: #d63384; color: #fff; font-weight: bold; cursor: pointer; }
            .error { color: #dc3545; font-size: 13px; margin-bottom: 10px; text-align: center; }
        </style>
    </head>
    <body>
        <form class="login-box" method="post">
            <h2>Accesso</h2>
            <?php if ($loginError): ?><div class="error"><?= htmlspecialchars($loginError) ?></div><?php endif; ?>
            <input type="text" name="username" placeholder="Username" autofocus required>
            <input type="password" name="password" placeholder="Password" required>
            <button type="submit">Accedi</button>
        </form>
    </body>
    </html>
    <?php
    exit;
}

// Configurazione DB SQLite
$dbFile = __DIR__ . '/racconti.sqlite';
$pdo = new PDO("sqlite:" . $dbFile);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Creazione tabella se non esiste
$pdo->exec("CREATE TABLE IF NOT EXISTS stories (
    hash TEXT PRIMARY KEY,
    title TEXT,
    author TEXT,
    pub_date TEXT,
    content TEXT,
    url TEXT,
    rating INTEGER DEFAULT 0
)");

// Cronologia delle visualizzazioni: una riga per ogni apertura di un racconto (data/ora in UTC)
$pdo->exec("CREATE TABLE IF NOT EXISTS story_views (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    hash TEXT NOT NULL,
    viewed_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S', 'now'))
)");
$pdo->exec("CREATE INDEX IF NOT EXISTS idx_story_views_hash ON story_views(hash, viewed_at)");

// Converte una data testuale (es. "13 Settembre 2026" o "13/09/2026") in formato ISO "YYYY-MM-DD",
// così l'ordinamento cronologico funziona con un semplice ORDER BY testuale.
// Ritorna null se il formato non è riconosciuto (in tal caso il valore originale viene mantenuto).
function parseDateToIso($text) {
    $text = trim($text ?? '');
    if ($text === '') return null;

    static $months = [
        'gennaio' => 1, 'febbraio' => 2, 'marzo' => 3, 'aprile' => 4,
        'maggio' => 5, 'giugno' => 6, 'luglio' => 7, 'agosto' => 8,
        'settembre' => 9, 'ottobre' => 10, 'novembre' => 11, 'dicembre' => 12
    ];

    // Formato "13 Settembre 2026" (con eventuale testo attorno, es. "Pubblicato il 13 Settembre 2026")
    if (preg_match('/(\d{1,2})\s+([A-Za-zàèéìòù]+)\s+(\d{4})/u', $text, $m)) {
        $monthName = mb_strtolower($m[2], 'UTF-8');
        if (isset($months[$monthName])) {
            return sprintf('%04d-%02d-%02d', (int)$m[3], $months[$monthName], (int)$m[1]);
        }
    }

    // Formato numerico "13/09/2026" o "13-09-2026"
    if (preg_match('/(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/', $text, $m)) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
    }

    // Già in formato ISO "2026-09-13[...]"
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m)) {
        return sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
    }

    return null;
}

// Rimuove dal frammento HTML tutti gli elementi che hanno la classe CSS indicata (gestisce correttamente markup annidato)
function stripElementsByClass($html, $class) {
    if (trim($html ?? '') === '') return $html;

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    @$dom->loadHTML('<?xml encoding="UTF-8"><div id="__wrapper__">' . $html . '</div>');
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' $class ')]");
    foreach ($nodes as $node) {
        $node->parentNode->removeChild($node);
    }

    $wrapper = $xpath->query("//div[@id='__wrapper__']")->item(0);
    if (!$wrapper) return $html;

    $result = '';
    foreach ($wrapper->childNodes as $child) {
        $result .= $dom->saveHTML($child);
    }
    return $result;
}

// Host da cui è consentito scaricare contenuti (protezione SSRF)
const ALLOWED_HOSTS = ['raccontimilu.com', 'www.raccontimilu.com'];

// Verifica che l'URL sia https, senza credenziali/porta e su un host consentito
function isAllowedUrl($url) {
    if (!is_string($url) || $url === '') return false;
    $parts = parse_url($url);
    if ($parts === false) return false;
    if (strtolower($parts['scheme'] ?? '') !== 'https') return false;
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return false;
    return in_array(strtolower($parts['host'] ?? ''), ALLOWED_HOSTS, true);
}

// Funzione helper per le richieste cURL.
// I redirect vengono seguiti manualmente, validando ogni destinazione, così non si può essere
// rimbalzati verso host interni o protocolli diversi da HTTPS.
function fetchHtml($url, $maxRedirects = 5) {
    for ($i = 0; $i <= $maxRedirects; $i++) {
        if (!isAllowedUrl($url)) return false;

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $html = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $redirect = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);

        if ($status >= 300 && $status < 400 && $redirect) {
            $url = $redirect;
            continue;
        }
        return $html;
    }
    return false;
}

// Ripulisce l'HTML di un racconto lasciando solo tag di formattazione innocui e nessun attributo
// (protezione XSS: il contenuto proviene da un sito esterno con testi inviati dagli utenti).
function sanitizeStoryHtml($html) {
    if (trim($html ?? '') === '') return '';

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><div id="__wrapper__">' . $html . '</div>', LIBXML_NONET);
    libxml_clear_errors();

    $wrapper = (new DOMXPath($dom))->query("//div[@id='__wrapper__']")->item(0);
    return $wrapper ? sanitizeChildren($wrapper) : '';
}

function sanitizeChildren(DOMNode $node) {
    // Tag mantenuti (senza attributi)
    static $allowed = ['p', 'br', 'em', 'strong', 'i', 'b', 'u', 's', 'blockquote', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr'];
    static $void = ['br', 'hr'];
    // Tag rimossi insieme a tutto il loro contenuto
    static $drop = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'svg', 'math',
                    'noscript', 'template', 'form', 'input', 'button', 'select', 'textarea', 'link', 'meta', 'base',
                    'img', 'picture', 'video', 'audio', 'source', 'canvas', 'head', 'title'];

    $out = '';
    foreach ($node->childNodes as $child) {
        if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
            $out .= htmlspecialchars($child->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        } elseif ($child->nodeType === XML_ELEMENT_NODE) {
            $name = strtolower($child->nodeName);
            if (in_array($name, $drop, true)) continue;
            if (in_array($name, $void, true)) {
                $out .= "<$name>";
            } elseif (in_array($name, $allowed, true)) {
                $out .= "<$name>" . sanitizeChildren($child) . "</$name>";
            } else {
                // Tag non consentito ma innocuo (div, span, a, ...): mantiene solo il contenuto
                $out .= sanitizeChildren($child);
            }
        }
        // Commenti, processing instruction, ecc. vengono scartati
    }
    return $out;
}

// true se $name è il nome di un'entità HTML valida (es. "egrave", non "Valy")
function isHtmlEntityName($name) {
    return html_entity_decode("&$name;", ENT_QUOTES | ENT_HTML5, 'UTF-8') !== "&$name;";
}

// Ripara le entità HTML scritte male nei testi del sito sorgente:
// - "&egrave" senza ';', anche attaccata alla parola dopo ("&egravene")  -> "&egrave;"
// - entità già ridotte a testo dal parser DOM ("&amp;egrave", "&amp;egrave;") -> "&egrave;"
// - ';' aggiunto per errore a nomi che non sono entità ("Andre&Valy;", "T&D;") -> tolto
function fixEntities($text) {
    $text = $text ?? '';
    // Entità comuni nei racconti in italiano: riconosciute anche se seguite direttamente da lettere
    static $common = 'agrave|aacute|egrave|eacute|igrave|iacute|ograve|oacute|ugrave|uacute|'
                   . 'Agrave|Aacute|Egrave|Eacute|Igrave|Iacute|Ograve|Oacute|Ugrave|Uacute|'
                   . 'laquo|raquo|lsquo|rsquo|ldquo|rdquo|hellip|ndash|mdash|nbsp|quot|lt|gt';

    $text = preg_replace("/&(?:amp;)?($common)(?!;)/", '&$1;', $text);
    $text = preg_replace("/&amp;($common);/", '&$1;', $text);

    // Altre entità senza ';' (solo se il nome è un'entità valida)
    $text = preg_replace_callback('/&([a-zA-Z][a-zA-Z0-9]*)(?![a-zA-Z0-9#;])/', function ($m) {
        return isHtmlEntityName($m[1]) ? "&{$m[1]};" : $m[0];
    }, $text);

    // Toglie il ';' dai nomi che non sono entità
    return preg_replace_callback('/&(amp;)?([a-zA-Z][a-zA-Z0-9]*);/', function ($m) {
        return isHtmlEntityName($m[2]) ? $m[0] : "&{$m[1]}{$m[2]}";
    }, $text);
}

// Router API
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    libxml_use_internal_errors(true);

    try {
        switch ($_GET['api']) {

            case 'fix_entities':
                set_time_limit(600);
                $stmt = $pdo->query("SELECT hash, title, content FROM stories");
                $stories = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $updateStmt = $pdo->prepare("UPDATE stories SET title = ?, content = ? WHERE hash = ?");
                $updatedCount = 0;

                // Un'unica transazione: con SQLite migliaia di UPDATE separati sarebbero molto lenti
                $pdo->beginTransaction();
                foreach ($stories as $story) {
                    // Titolo: testo semplice, le entità vengono decodificate in UTF-8 (in pagina è sempre mostrato con escape)
                    $titleClean = html_entity_decode(fixEntities($story['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8');

                    // Contenuto: è HTML, quindi NON va decodificato (trasformerebbe "&lt;svg ...&gt;" in markup vero).
                    // Il parser DOM decodifica già le entità nei nodi di testo e la sanitizzazione rimuove tag/attributi pericolosi.
                    $contentClean = sanitizeStoryHtml(fixEntities($story['content']));

                    if ($titleClean !== $story['title'] || $contentClean !== $story['content']) {
                        $updateStmt->execute([$titleClean, $contentClean, $story['hash']]);
                        $updatedCount++;
                    }
                }
                $pdo->commit();

                echo json_encode(['success' => true, 'updated' => $updatedCount]);
                break;

            case 'fix_dates':
                // Converte le date già salvate (testo in italiano, es. "13 Settembre 2026") in formato ISO "YYYY-MM-DD",
                // così l'ordinamento "Più recenti"/"Meno recenti" rispetta correttamente anno/mese/giorno.
                $stmt = $pdo->query("SELECT hash, pub_date FROM stories");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $updateStmt = $pdo->prepare("UPDATE stories SET pub_date = ? WHERE hash = ?");
                $updatedCount = 0;
                $skippedCount = 0;

                foreach ($rows as $row) {
                    $iso = parseDateToIso($row['pub_date']);
                    if ($iso !== null && $iso !== $row['pub_date']) {
                        $updateStmt->execute([$iso, $row['hash']]);
                        $updatedCount++;
                    } elseif ($iso === null) {
                        $skippedCount++;
                    }
                }

                echo json_encode(['success' => true, 'updated' => $updatedCount, 'skipped' => $skippedCount]);
                break;

            case 'fix_images':
                // Rimuove i tag <img> (incluse le eventuali varianti self-closed) dal contenuto già salvato.
                $stmt = $pdo->query("SELECT hash, content FROM stories");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $updateStmt = $pdo->prepare("UPDATE stories SET content = ? WHERE hash = ?");
                $updatedCount = 0;

                foreach ($rows as $row) {
                    $cleanContent = preg_replace('/<img\b[^>]*>/i', '', $row['content']);
                    if ($cleanContent !== $row['content']) {
                        $updateStmt->execute([$cleanContent, $row['hash']]);
                        $updatedCount++;
                    }
                }

                echo json_encode(['success' => true, 'updated' => $updatedCount]);
                break;

            case 'fix_related':
                // Rimuove il blocco <div class="milu-related">...</div> dal contenuto già salvato.
                $stmt = $pdo->query("SELECT hash, content FROM stories");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $updateStmt = $pdo->prepare("UPDATE stories SET content = ? WHERE hash = ?");
                $updatedCount = 0;

                foreach ($rows as $row) {
                    $cleanContent = stripElementsByClass($row['content'], 'milu-related');
                    if ($cleanContent !== $row['content']) {
                        $updateStmt->execute([$cleanContent, $row['hash']]);
                        $updatedCount++;
                    }
                }

                echo json_encode(['success' => true, 'updated' => $updatedCount]);
                break;

            case 'get_count':
                $total = (int)$pdo->query("SELECT COUNT(*) FROM stories")->fetchColumn();
                echo json_encode(['total' => $total]);
                break;

            case 'get_max_pages':
                $html = fetchHtml("https://raccontimilu.com/racconti-erotici/racconti-erotici-sulla-dominazione/");
                $dom = new DOMDocument();
                @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
                $xpath = new DOMXPath($dom);

                $pages = $xpath->query('//nav[@id="pagination"]//a[contains(@class, "page-numbers")]');
                $max = 1;
                foreach ($pages as $node) {
                    $val = intval(trim($node->nodeValue));
                    if ($val > $max) $max = $val;
                }
                echo json_encode(['max_pages' => $max]);
                break;

            case 'fetch_page':
                $page = intval($_GET['p']);
                $url = "https://raccontimilu.com/racconti-erotici/racconti-erotici-sulla-dominazione/" . ($page > 1 ? "page/$page/" : "");
                $html = fetchHtml($url);
                $dom = new DOMDocument();
                @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
                $xpath = new DOMXPath($dom);

                $nodes = $xpath->query('//article//div[contains(@class, "post-header")]//h3[contains(@class, "title")]/a | //article//h3/a | //article//h2/a');
                $urls = [];
                // true se nella pagina c'è almeno un racconto già scaricato correttamente:
                // il client usa questa informazione per fermare il download incrementale
                $foundExisting = false;

                // Seleziona i link non ancora presenti o con contenuto fallito
                $stmt = $pdo->prepare("SELECT content FROM stories WHERE hash = ?");

                foreach ($nodes as $node) {
                    $storyUrl = $node->getAttribute('href');
                    if (!empty($storyUrl)) {
                        $hash = md5($storyUrl);
                        $stmt->execute([$hash]);
                        $row = $stmt->fetch(PDO::FETCH_ASSOC);
                        if (!$row || $row['content'] === 'Contenuto non trovato.' || empty($row['content'])) {
                            $urls[] = $storyUrl;
                        } else {
                            $foundExisting = true;
                        }
                    }
                }
                echo json_encode([
                    'urls' => array_values(array_unique($urls)),
                    'found_existing' => $foundExisting,
                ]);
                break;

            case 'fetch_story':
                $url = $_GET['url'] ?? '';
                if (!isAllowedUrl($url)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'URL non consentito']);
                    break;
                }
                $hash = md5($url);

                $html = fetchHtml($url);
                if (!$html) {
                    echo json_encode(['success' => false, 'error' => 'Impossibile scaricare la pagina']);
                    break;
                }

                $dom = new DOMDocument();
                // Le entità vanno riparate prima del parsing: dopo, "&egrave" sarebbe già diventato testo
                @$dom->loadHTML(mb_convert_encoding(fixEntities($html), 'HTML-ENTITIES', 'UTF-8'));
                $xpath = new DOMXPath($dom);

                // Estrazione Titolo
                $titleNode = $xpath->query('//h1[contains(@class, "title") or contains(@class, "entry-title") or contains(@class, "post-title")] | //h1')->item(0);
                $title = $titleNode ? trim($titleNode->nodeValue) : 'Titolo Sconosciuto';

                // Estrazione Autore
                $authorNode = $xpath->query('//a[@rel="author"] | //span[contains(@class, "author")] | //div[contains(@class, "author")]')->item(0);
                $author = $authorNode ? trim($authorNode->nodeValue) : 'Anonimo';

                // Estrazione Data (preferisce l'attributo datetime del tag <time>, se presente, altrimenti il testo visibile)
                $dateNode = $xpath->query('//time | //span[contains(@class, "date")] | //span[contains(@class, "posted-on")]')->item(0);
                $dateText = $dateNode ? trim($dateNode->nodeValue) : '';
                $dateAttr = ($dateNode && $dateNode->nodeName === 'time') ? trim($dateNode->getAttribute('datetime')) : '';

                $dateIso = parseDateToIso($dateAttr) ?? parseDateToIso($dateText);
                // Salva in formato ISO (ordinabile cronologicamente); se il formato non è riconosciuto, mantiene il testo originale
                $date = $dateIso ?? $dateText;

                // Estrazione Contenuto
                $contentNode = $xpath->query(
                        '//div[contains(@class, "entry-content")] | ' .
                        '//div[contains(@class, "post-content")] | ' .
                        '//div[contains(@class, "post-entry")] | ' .
                        '//div[contains(@class, "pf-content")] | ' .
                        '//div[contains(@class, "story-content")] | ' .
                        '//article//div[contains(@class, "content")]'
                )->item(0);

                $rawHtml = '';
                if ($contentNode) {
                    $rawHtml = $dom->saveHTML($contentNode);
                } else {
                    $paragraphs = $xpath->query('//article//p | //main//p');
                    if ($paragraphs->length > 0) {
                        foreach ($paragraphs as $p) {
                            $rawHtml .= $dom->saveHTML($p);
                        }
                    }
                }

                $cleanContent = '';
                if (!empty(trim($rawHtml))) {
                    // Rimuove il blocco "racconti correlati", poi tiene solo la formattazione innocua
                    // (link e immagini vengono eliminati dalla sanitizzazione)
                    $cleanContent = stripElementsByClass(fixEntities($rawHtml), 'milu-related');
                    $cleanContent = sanitizeStoryHtml($cleanContent);
                }
                if (trim(strip_tags($cleanContent)) === '') {
                    $cleanContent = "Contenuto non trovato.";
                }

                // Titolo: normalizza entità senza ';' e decodifica in UTF-8 reale (testo semplice)
                $title = html_entity_decode(fixEntities($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');

                $stmt = $pdo->prepare("
                    INSERT INTO stories (hash, title, author, pub_date, content, url) 
                    VALUES (?, ?, ?, ?, ?, ?)
                    ON CONFLICT(hash) DO UPDATE SET 
                        title = excluded.title,
                        author = excluded.author,
                        pub_date = excluded.pub_date,
                        content = excluded.content,
                        url = excluded.url
                    WHERE content = 'Contenuto non trovato.' OR content = ''
                ");
                $stmt->execute([$hash, $title, $author, $date, $cleanContent, $url]);

                echo json_encode(['success' => true, 'hash' => $hash]);
                break;

            case 'get_stories':
                $limit = 16;
                $offset = isset($_GET['offset']) ? intval($_GET['offset']) : 0;
                $sort = $_GET['sort'] ?? 'date_desc';

                $rawKw = $_GET['keywords'] ?? '';
                $keywords = json_decode($rawKw, true);
                if (!is_array($keywords)) {
                    $keywords = [];
                }

                $whereClauses = [];
                $params = [];

                foreach ($keywords as $i => $kw) {
                    // Compatta spazi multipli o tabulazioni nella locuzione cercata
                    $kwClean = trim(preg_replace('/\s+/', ' ', $kw));
                    if ($kwClean === '') continue;

                    // Normalizza a capo e &nbsp; presenti nel campo content in SQLite
                    $whereClauses[] = "(
            title LIKE :kw$i 
            OR REPLACE(REPLACE(REPLACE(content, CHAR(10), ' '), CHAR(13), ' '), '&nbsp;', ' ') LIKE :kw$i
        )";
                    $params[":kw$i"] = "%" . $kwClean . "%";
                }

                // Filtro per autore (corrispondenza esatta)
                // Normalizza &nbsp; e spazi ai bordi; autore vuoto/NULL = 'Anonimo' (come mostrato in pagina)
                $authorFilter = isset($_GET['author']) ? trim(str_replace("\xC2\xA0", ' ', $_GET['author'])) : '';
                if ($authorFilter !== '') {
                    $whereClauses[] = "COALESCE(NULLIF(TRIM(REPLACE(REPLACE(REPLACE(REPLACE(author, char(160), ' '), CHAR(10), ' '), CHAR(13), ' '), CHAR(9), ' ')), ''), 'Anonimo') = :author";
                    $params[':author'] = $authorFilter;
                }

                // Cronologia: mostra solo i racconti già visualizzati
                if ($sort === 'viewed_desc') {
                    $whereClauses[] = "v.last_viewed IS NOT NULL";
                }

                $whereSql = count($whereClauses) > 0 ? "WHERE " . implode(" AND ", $whereClauses) : "";

                // Unisce a ogni racconto l'ultima visualizzazione e il numero di letture
                $fromSql = "FROM stories s LEFT JOIN (
                    SELECT hash AS v_hash, MAX(viewed_at) AS last_viewed, COUNT(*) AS view_count
                    FROM story_views GROUP BY hash
                ) v ON v.v_hash = s.hash";

                switch ($sort) {
                    case 'viewed_desc':
                        $orderSql = "ORDER BY v.last_viewed DESC";
                        break;
                    case 'date_asc':
                        $orderSql = "ORDER BY pub_date ASC";
                        break;
                    case 'title_asc':
                    case 'title':
                        $orderSql = "ORDER BY title ASC";
                        break;
                    case 'title_desc':
                        $orderSql = "ORDER BY title DESC";
                        break;
                    case 'rating_desc':
                    case 'rating':
                        $orderSql = "ORDER BY rating DESC";
                        break;
                    case 'date_desc':
                    case 'date':
                    default:
                        $orderSql = "ORDER BY pub_date DESC";
                        break;
                }

                // Conteggio totale storie nel DB
                $totalCount = (int)$pdo->query("SELECT COUNT(*) FROM stories")->fetchColumn();

                // Conteggio storie filtrate
                $stmtCount = $pdo->prepare("SELECT COUNT(*) $fromSql $whereSql");
                $stmtCount->execute($params);
                $filteredCount = (int)$stmtCount->fetchColumn();

                $sql = "SELECT s.hash, s.title, s.author, s.pub_date, s.rating, s.content, v.last_viewed, COALESCE(v.view_count, 0) AS view_count
                        $fromSql $whereSql $orderSql LIMIT $limit OFFSET $offset";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);

                $stories = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($stories as &$story) {
                    // Sanitizza anche in uscita: protegge dai contenuti già salvati prima dell'introduzione del filtro
                    $story['content'] = sanitizeStoryHtml($story['content']);
                    $story['excerpt'] = mb_substr(trim(html_entity_decode(strip_tags($story['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 0, 200);
                }
                unset($story);

                echo json_encode([
                        'stories' => $stories,
                        'total' => $totalCount,
                        'filtered' => $filteredCount
                ]);
                break;

            case 'rate':
                $hash = $_GET['hash'];
                $rating = max(0, min(5, intval($_GET['rating']))); // Garantisce un valore tra 0 e 5
                $stmt = $pdo->prepare("UPDATE stories SET rating = ? WHERE hash = ?");
                $stmt->execute([$rating, $hash]);
                echo json_encode(['success' => true, 'rating' => $rating]);
                break;

            case 'view':
                // Registra una visualizzazione (solo per racconti esistenti)
                $hash = (string)($_GET['hash'] ?? '');
                $stmt = $pdo->prepare("INSERT INTO story_views (hash) SELECT hash FROM stories WHERE hash = ?");
                $stmt->execute([$hash]);
                $row = $pdo->prepare("SELECT MAX(viewed_at) AS last_viewed, COUNT(*) AS view_count FROM story_views WHERE hash = ?");
                $row->execute([$hash]);
                echo json_encode(['success' => $stmt->rowCount() > 0] + $row->fetch(PDO::FETCH_ASSOC));
                break;

            case 'clear_history':
                $deleted = $pdo->exec("DELETE FROM story_views");
                echo json_encode(['success' => true, 'deleted' => $deleted]);
                break;
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Racconti Erotici - Dominazione</title>
    <style>
        :root {
            --bg-color: #f4f4f9;
            --text-color: #333;
            --card-bg: #fff;
            --primary: #d63384;
            --secondary: #6c757d;
            --border: #ddd;
            --star-empty: #ccc;
            --star-fill: #f39c12;
            --modal-bg: rgba(0,0,0,0.8);
            --badge-bg: #e9ecef;
        }
        [data-theme="dark"] {
            --bg-color: #121212;
            --text-color: #e0e0e0;
            --card-bg: #1e1e1e;
            --primary: #ff66a3;
            --secondary: #a0a0a0;
            --border: #333;
            --star-empty: #444;
            --star-fill: #f39c12;
            --modal-bg: rgba(0,0,0,0.9);
            --badge-bg: #2a2a2a;
        }

        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: var(--bg-color); color: var(--text-color); margin: 0; padding: 0; transition: all 0.3s ease; }

        header { background: var(--card-bg); padding: 15px 20px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); position: sticky; top: 0; z-index: 100; border-bottom: 1px solid var(--border); }
        .header-controls { display: flex; flex-wrap: wrap; gap: 15px; align-items: center; justify-content: space-between; }
        .control-group { display: flex; align-items: center; gap: 10px; }

        .db-count-badge { font-size: 13px; font-weight: normal; background: var(--badge-bg); padding: 4px 10px; border-radius: 12px; border: 1px solid var(--border); white-space: nowrap; color: var(--text-color); }

        button, select, input { padding: 8px 12px; border: 1px solid var(--border); border-radius: 5px; background: var(--bg-color); color: var(--text-color); cursor: pointer; }
        button.primary { background: var(--primary); color: white; border: none; font-weight: bold; }
        button.danger { background: #dc3545; color: white; border: none; font-weight: bold; }

        .search-container { display: flex; align-items: center; background: var(--bg-color); border: 1px solid var(--border); padding: 5px; border-radius: 5px; flex-grow: 1; max-width: 500px; flex-wrap: wrap; gap: 5px; }
        .search-container input { border: none; outline: none; flex-grow: 1; background: transparent; color: var(--text-color); padding: 5px; }
        .tag { background: var(--primary); color: white; padding: 2px 8px; border-radius: 12px; font-size: 12px; display: flex; align-items: center; gap: 5px; }
        .tag span { cursor: pointer; font-weight: bold; }
        .tag.tag-author { background: var(--secondary); }
        .author-link { color: var(--primary); cursor: pointer; text-decoration: underline; text-underline-offset: 2px; }
        .author-link:hover { opacity: 0.8; }

        .grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 20px; padding: 20px; max-width: 1400px; margin: 0 auto; }
        @media(max-width: 1024px) { .grid { grid-template-columns: repeat(3, 1fr); } }
        @media(max-width: 768px) { .grid { grid-template-columns: repeat(2, 1fr); } }
        @media(max-width: 480px) { .grid { grid-template-columns: 1fr; } }

        .card { background: var(--card-bg); border: 1px solid var(--border); border-radius: 8px; padding: 15px; display: flex; flex-direction: column; cursor: pointer; transition: transform 0.2s; box-shadow: 0 4px 6px rgba(0,0,0,0.05); }
        .card:hover { transform: translateY(-5px); }
        .card-title { font-size: 16px; font-weight: bold; margin-bottom: 5px; color: var(--primary); }
        .card-meta { font-size: 12px; color: var(--secondary); margin-bottom: 10px; }
        .card-viewed { font-size: 11px; color: var(--secondary); margin-top: 8px; font-style: italic; }
        #btnHistory.active { background: var(--primary); color: white; border-color: var(--primary); }
        .card-excerpt { font-size: 14px; flex-grow: 1; line-height: 1.4; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 4; -webkit-box-orient: vertical; }

        /* Sistema Stelle con Hover Dinamico */
        .rating-container { display: flex; align-items: center; gap: 8px; margin-top: 10px; }
        .rating { display: inline-flex; flex-direction: row-reverse; justify-content: flex-end; gap: 3px; font-size: 20px; user-select: none; }
        .rating span { cursor: pointer; color: var(--star-empty); transition: color 0.15s ease, transform 0.1s ease; }
        .rating span:hover { transform: scale(1.2); }

        .btn-clear-rating { background: none; border: none; color: var(--secondary); cursor: pointer; font-size: 16px; padding: 0 4px; line-height: 1; opacity: 0.6; transition: opacity 0.2s, color 0.2s; display: inline-flex; align-items: center; justify-content: center; }
        .btn-clear-rating:hover { opacity: 1; color: #dc3545; }

        /* Selezione fissa (Active) */
        .rating span.active,
        .rating span.active ~ span { color: var(--star-fill); }

        /* Anteprima Hover (sovrascrive lo stato attivo) */
        .rating:hover span { color: var(--star-empty); }
        .rating span:hover,
        .rating span:hover ~ span { color: var(--star-fill) !important; }

        .progress-container { width: 100%; margin-top: 10px; display: none; }
        .progress-bar-wrapper { width: 100%; background: var(--border); border-radius: 4px; height: 10px; margin-top: 5px; overflow: hidden; }
        .progress-bar { height: 100%; background: var(--primary); width: 0%; transition: width 0.2s; }
        .progress-text { font-size: 12px; margin-top: 3px; color: var(--secondary); display: flex; justify-content: space-between; }

        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: var(--modal-bg); z-index: 1000; overflow-y: auto; }
        .modal-content { background: var(--card-bg); max-width: 90%; margin: 40px auto; padding: 40px; border-radius: 8px; position: relative; font-size: 18px; line-height: 1.6; }
        .modal-header-info { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 10px; }
        .modal-close { position: absolute; top: 15px; right: 20px; font-size: 28px; cursor: pointer; font-weight: bold; color: var(--secondary); }

        .loader { text-align: center; padding: 30px; color: var(--secondary); font-style: italic; min-height: 50px; display: flex; justify-content: center; align-items: center; }
        .spinner { width: 36px; height: 36px; border: 4px solid var(--border); border-top-color: var(--primary); border-radius: 50%; animation: spin 0.8s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }

        /* Riepilogo del download (SweetAlert2), con i colori del tema */
        .swal2-popup { background: var(--card-bg); color: var(--text-color); }
        .swal2-title, .swal2-html-container { color: var(--text-color); }
        .sync-stats { width: 100%; border-collapse: collapse; font-size: 15px; text-align: left; }
        .sync-stats td { padding: 6px 4px; border-bottom: 1px solid var(--border); }
        .sync-stats td:last-child { text-align: right; font-weight: bold; }
        .sync-stats-note { margin-top: 12px; font-size: 13px; color: var(--secondary); }
    </style>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>
<body>

<header>
    <div class="header-controls">
        <div class="control-group">
            <h2 style="margin: 0; font-size: 20px; display: flex; align-items: center; gap: 10px;">
                Racconti Dominazione
                <span class="db-count-badge" id="dbCountBadge">📁 racconti: <strong>0</strong></span>
            </h2>
            <button id="themeToggle" title="Cambia Tema">🌓</button>
            <a href="?logout" style="text-decoration:none;"><button type="button" title="Esci">🚪 Logout</button></a>
        </div>

        <div class="search-container" id="searchContainer">
            <input type="text" id="searchInput" placeholder="Digita e premi invio per filtrare (AND)...">
        </div>

        <div class="control-group">
            <select id="sortSelect">
                <option value="date_desc">⏳ Più recenti</option>
                <option value="date_asc">⏳ Meno recenti</option>
                <option value="title_asc">🔼️ Titolo (A - Z)</option>
                <option value="title_desc">🔽 Titolo (Z - A)</option>
                <option value="rating_desc">⭐ Voto più alto</option>
                <option value="viewed_desc">🕘 Visti di recente</option>
            </select>
            <button id="btnHistory" type="button" title="Cronologia delle visualizzazioni">🕘 Cronologia</button>
            <button id="btnClearHistory" type="button" title="Cancella la cronologia delle visualizzazioni" style="display:none;">🗑️ Svuota</button>
            <label title="Analizza tutte le pagine invece di fermarsi al primo racconto già scaricato (utile dopo un download interrotto)" style="display:inline-flex; align-items:center; gap:4px; cursor:pointer;">
                <input type="checkbox" id="chkFullSync"> Completo
            </label>
            <button id="btnSync" class="primary">Avvia Download</button>
        </div>
    </div>

    <div class="progress-container" id="progressContainer">
        <div class="progress-text">
            <span id="pageProgressText">Pagine: 0 / 0</span>
            <span id="storyProgressText">Racconti scaricati: 0</span>
        </div>
        <div class="progress-bar-wrapper">
            <div class="progress-bar" id="progressBar"></div>
        </div>
    </div>
</header>

<div class="grid" id="storyGrid"></div>
<div id="scrollSentinel" class="loader"><div class="spinner" title="Caricamento..."></div></div>

<div class="modal" id="readerModal">
    <div class="modal-content">
        <span class="modal-close" onclick="closeModal()">&times;</span>
        <h1 id="modalTitle" style="color: var(--primary); margin-top: 10px;"></h1>
        <div class="modal-header-info">
            <span style="color: var(--secondary); font-size: 14px;" id="modalMeta"></span>
            <div id="modalRating"></div>
        </div>
        <hr style="border: 0; border-top: 1px solid var(--border); margin: 15px 0 25px 0;">
        <div id="modalBody"></div>
    </div>
</div>

<script>
    const themeToggle = document.getElementById('themeToggle');
    let currentTheme = localStorage.getItem('theme') || 'light';
    document.documentElement.setAttribute('data-theme', currentTheme);

    themeToggle.addEventListener('click', () => {
        currentTheme = currentTheme === 'light' ? 'dark' : 'light';
        document.documentElement.setAttribute('data-theme', currentTheme);
        localStorage.setItem('theme', currentTheme);
    });

    let offset = 0;
    let isLoading = false;
    let loadToken = 0;
    let hasMore = true;
    let keywords = [];
    let authorFilter = '';

    const searchInput = document.getElementById('searchInput');
    const searchContainer = document.getElementById('searchContainer');

    searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && searchInput.value.trim() !== '') {
            addKeyword(searchInput.value.trim());
            searchInput.value = '';
            reloadGrid();
        }
    });

    function addKeyword(word) {
        if (keywords.includes(word)) return;
        keywords.push(word);
        renderKeywords();
    }

    function removeKeyword(word) {
        keywords = keywords.filter(k => k !== word);
        renderKeywords();
        reloadGrid();
    }

    function renderKeywords() {
        document.querySelectorAll('.tag').forEach(el => el.remove());
        keywords.slice().reverse().forEach(word => {
            const tagEl = document.createElement('div');
            tagEl.className = 'tag';

            const textNode = document.createTextNode(word + ' ');
            tagEl.appendChild(textNode);

            const closeBtn = document.createElement('span');
            closeBtn.innerHTML = '&times;';
            closeBtn.style.cursor = 'pointer';
            closeBtn.addEventListener('click', () => removeKeyword(word));

            tagEl.appendChild(closeBtn);
            searchContainer.insertBefore(tagEl, searchInput);
        });

        // Tag del filtro autore (sempre per primo)
        if (authorFilter) {
            const tagEl = document.createElement('div');
            tagEl.className = 'tag tag-author';
            tagEl.title = 'Filtro autore';
            tagEl.appendChild(document.createTextNode('✍️ ' + authorFilter + ' '));

            const closeBtn = document.createElement('span');
            closeBtn.innerHTML = '&times;';
            closeBtn.addEventListener('click', clearAuthorFilter);

            tagEl.appendChild(closeBtn);
            searchContainer.insertBefore(tagEl, searchContainer.firstChild);
        }
    }

    // Mostra tutti i racconti dell'autore indicato
    function filterByAuthor(author) {
        if (!author) return;
        authorFilter = author;
        closeModal();
        renderKeywords();
        reloadGrid();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function clearAuthorFilter() {
        authorFilter = '';
        renderKeywords();
        reloadGrid();
    }

    // Crea uno span cliccabile con il nome dell'autore
    function createAuthorLink(author) {
        const el = document.createElement('span');
        el.className = 'author-link';
        el.textContent = author || 'Anonimo';
        el.title = 'Mostra tutti i racconti di questo autore';
        el.addEventListener('click', (e) => {
            e.stopPropagation();
            filterByAuthor(author);
        });
        return el;
    }

    const sortSelect = document.getElementById('sortSelect');
    const btnHistory = document.getElementById('btnHistory');
    const btnClearHistory = document.getElementById('btnClearHistory');
    let sortBeforeHistory = 'date_desc';

    sortSelect.addEventListener('change', reloadGrid);

    // Il pulsante Cronologia alterna la vista "Visti di recente" e l'ordinamento precedente
    btnHistory.addEventListener('click', () => {
        if (sortSelect.value === 'viewed_desc') {
            sortSelect.value = sortBeforeHistory;
        } else {
            sortBeforeHistory = sortSelect.value;
            sortSelect.value = 'viewed_desc';
        }
        reloadGrid();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    btnClearHistory.addEventListener('click', async () => {
        if (!confirm('Cancellare tutta la cronologia delle visualizzazioni?')) return;
        try {
            await fetch('?api=clear_history');
        } catch (e) {
            console.error('Errore durante la cancellazione della cronologia:', e);
        }
        reloadGrid();
    });

    function updateHistoryUI() {
        const inHistory = sortSelect.value === 'viewed_desc';
        btnHistory.classList.toggle('active', inHistory);
        btnClearHistory.style.display = inHistory ? 'inline-block' : 'none';
    }

    // Formatta la data/ora UTC della cronologia ("YYYY-MM-DD HH:MM:SS") nell'ora locale
    function formatViewedAt(val) {
        if (!val) return '';
        const d = new Date(val.replace(' ', 'T') + 'Z');
        if (isNaN(d)) return val;
        return d.toLocaleString('it-IT', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    function viewedText(story) {
        if (!story.last_viewed) return '';
        const n = parseInt(story.view_count) || 1;
        return `👁️ Visto il ${formatViewedAt(story.last_viewed)}` + (n > 1 ? ` (${n} volte)` : '');
    }

    function reloadGrid() {
        updateHistoryUI();
        document.getElementById('storyGrid').innerHTML = '';
        document.getElementById('scrollSentinel').innerHTML = '<div class="spinner" title="Caricamento..."></div>';
        offset = 0;
        hasMore = true;
        loadToken++;        // invalida eventuali richieste ancora in corso
        isLoading = false;
        loadStories();
    }

    function escapeHtml(str) {
        if (!str) return '';
        return str.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
    }

    // Formatta una data ISO ("YYYY-MM-DD") in formato leggibile italiano; se il formato non è riconosciuto, ritorna il valore originale
    function formatDate(val) {
        if (!val) return '';
        const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(val);
        if (!m) return val;
        const d = new Date(Date.UTC(parseInt(m[1]), parseInt(m[2]) - 1, parseInt(m[3])));
        return d.toLocaleDateString('it-IT', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
    }

    function formatNumber(val) {
        if (val === null || val === undefined) return '0';
        return val.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
    }

    // Aggiorna il badge del numero di racconti nel DB
    function updateDbCount(total, filtered = null) {
        const badge = document.getElementById('dbCountBadge');
        if (!badge) return;

        const formattedTotal = formatNumber(total);

        if (filtered !== null && (keywords.length > 0 || authorFilter)) {
            const formattedFiltered = formatNumber(filtered);
            badge.innerHTML = `📁 racconti: <strong>${formattedTotal}</strong> <small style="opacity:0.8;">(${formattedFiltered} filtrati)</small>`;
        } else {
            badge.innerHTML = `📁 racconti: <strong>${formattedTotal}</strong>`;
        }
    }

    // Richiede in modo dedicato il conteggio dal DB
    async function fetchDbCount() {
        try {
            const res = await fetch('?api=get_count');
            const data = await res.json();
            if (data.total !== undefined) {
                updateDbCount(data.total);
            }
        } catch(e) {
            console.error("Errore recupero conteggio:", e);
        }
    }

    // Helper per generare l'HTML delle stelle e del tasto per annullare il voto
    function renderRatingHtml(hash, currentRating) {
        const showClear = currentRating > 0 ? 'inline-flex' : 'none';
        let html = `<div class="rating-container" data-hash="${hash}">`;
        html += `<div class="rating" data-hash="${hash}">`;
        for (let i = 5; i >= 1; i--) {
            const isActive = (i === currentRating) ? 'active' : '';
            html += `<span data-val="${i}" class="${isActive}" onclick="rateStory(event, '${hash}', ${i})" title="Vota ${i} stelle">★</span>`;
        }
        html += '</div>';
        html += `<button type="button" class="btn-clear-rating" onclick="rateStory(event, '${hash}', 0)" title="Annulla voto" style="display: ${showClear};">&times;</button>`;
        html += '</div>';
        return html;
    }

    async function loadStories() {
        if (isLoading || !hasMore) return;
        isLoading = true;
        const myToken = loadToken;

        const sort = document.getElementById('sortSelect').value;
        const kwJson = encodeURIComponent(JSON.stringify(keywords));
        const sentinel = document.getElementById('scrollSentinel');

        try {
            const authorParam = authorFilter ? `&author=${encodeURIComponent(authorFilter)}` : '';
            const res = await fetch(`?api=get_stories&offset=${offset}&sort=${sort}&keywords=${kwJson}${authorParam}`);
            if (!res.ok) throw new Error(`HTTP Error ${res.status}`);

            const data = await res.json();

            // Risposta di una richiesta superata (filtro/ordinamento cambiato nel frattempo): scartala
            if (myToken !== loadToken) return;

            // Retrocompatibilità sia per la nuova struttura che per eventuale array piano
            const stories = Array.isArray(data) ? data : (data.stories || []);

            if (data.total !== undefined) {
                updateDbCount(data.total, data.filtered);
            }

            if (!Array.isArray(stories)) throw new Error("Risposta API non valida");

            if (stories.length < 16) {
                hasMore = false;
            }

            const grid = document.getElementById('storyGrid');
            stories.forEach(story => {
                const card = document.createElement('div');
                card.className = 'card';
                card._storyData = story; // Salva la storia sull'elemento DOM
                card.onclick = (e) => {
                    if (!e.target.closest('.rating-container')) openModal(card._storyData);
                };

                card.innerHTML = `
                    <div class="card-title">${escapeHtml(story.title)}</div>
                    <div class="card-meta">Di <span class="author-slot"></span> - ${escapeHtml(formatDate(story.pub_date) || 'Data sconosciuta')}</div>
                    <div class="card-excerpt">${escapeHtml(story.excerpt)}...</div>
                    ${renderRatingHtml(story.hash, parseInt(story.rating) || 0)}
                    <div class="card-viewed">${escapeHtml(viewedText(story))}</div>
                `;
                card.querySelector('.author-slot').replaceWith(createAuthorLink(story.author));
                grid.appendChild(card);
            });

            offset += stories.length;

            if (!hasMore) {
                let emptyMsg = 'Nessun racconto presente nel database. Clicca su "Avvia Download".';
                if (sort === 'viewed_desc') emptyMsg = 'Nessun racconto nella cronologia.';
                else if (keywords.length > 0 || authorFilter) emptyMsg = 'Nessun racconto corrisponde ai filtri.';
                sentinel.innerText = grid.children.length === 0 ? emptyMsg : 'Nessun altro racconto.';
            } else {
                sentinel.innerHTML = '<div class="spinner" title="Caricamento..."></div>';
            }
        } catch(e) {
            console.error("Errore nel caricamento:", e);
        } finally {
            if (myToken === loadToken) {
                isLoading = false;
                checkSentinel();
            }
        }
    }

    function checkSentinel() {
        if (!hasMore || isLoading) return;
        const sentinel = document.getElementById('scrollSentinel');
        const rect = sentinel.getBoundingClientRect();
        if (rect.top <= window.innerHeight + 300) {
            loadStories();
        }
    }

    window.addEventListener('scroll', checkSentinel, { passive: true });
    window.addEventListener('resize', checkSentinel, { passive: true });

    const observer = new IntersectionObserver((entries) => {
        if (entries[0].isIntersecting) {
            loadStories();
        }
    }, { rootMargin: '300px' });

    observer.observe(document.getElementById('scrollSentinel'));

    function openModal(story) {
        document.getElementById('modalTitle').innerText = story.title;
        const meta = document.getElementById('modalMeta');
        meta.textContent = 'Autore: ';
        meta.appendChild(createAuthorLink(story.author));
        meta.appendChild(document.createTextNode(` | Data: ${formatDate(story.pub_date) || 'Sconosciuta'}`));
        document.getElementById('modalRating').innerHTML = renderRatingHtml(story.hash, parseInt(story.rating) || 0);
        document.getElementById('modalBody').innerHTML = story.content;
        document.getElementById('readerModal').style.display = 'block';
        document.body.style.overflow = 'hidden';
        recordView(story.hash);
    }

    // Salva la visualizzazione nella cronologia e aggiorna l'indicazione sulle schede
    async function recordView(hash) {
        try {
            const res = await fetch(`?api=view&hash=${encodeURIComponent(hash)}`);
            const data = await res.json();
            if (!data.success) return;
            document.querySelectorAll('.card').forEach(card => {
                if (card._storyData && card._storyData.hash === hash) {
                    card._storyData.last_viewed = data.last_viewed;
                    card._storyData.view_count = data.view_count;
                    card.querySelector('.card-viewed').textContent = viewedText(card._storyData);
                }
            });
        } catch (e) {
            console.error('Errore durante il salvataggio della visualizzazione:', e);
        }
    }

    function closeModal() {
        document.getElementById('readerModal').style.display = 'none';
        document.body.style.overflow = 'auto';
    }

    document.getElementById('readerModal').addEventListener('click', (e) => {
        if (e.target.id === 'readerModal') closeModal();
    });

    // Funzione di votazione (valore da 0 a 5, con 0 che annulla il voto)
    async function rateStory(event, hash, rating) {
        if (event) event.stopPropagation();

        // Aggiorna istantaneamente l'interfaccia sia nella scheda che nel Modal
        document.querySelectorAll(`.rating-container[data-hash="${hash}"]`).forEach(container => {
            const stars = container.querySelectorAll('.rating span');
            stars.forEach(star => {
                if (parseInt(star.getAttribute('data-val')) === rating) {
                    star.classList.add('active');
                } else {
                    star.classList.remove('active');
                }
            });

            const clearBtn = container.querySelector('.btn-clear-rating');
            if (clearBtn) {
                clearBtn.style.display = rating > 0 ? 'inline-flex' : 'none';
            }

            // Aggiorna anche il dato salvato nell'oggetto card
            const card = container.closest('.card');
            if (card && card._storyData) {
                card._storyData.rating = rating;
            }
        });

        // Invio al backend
        try {
            await fetch(`?api=rate&hash=${hash}&rating=${rating}`);
        } catch(e) {
            console.error("Errore durante il salvataggio del voto:", e);
        }
    }

    let isSyncing = false;
    let abortController = null;
    let storyQueue = [];

    let maxPages = 0;
    let nextPage = 1;
    let pagesProcessed = 0;
    let pagesDone = false;       // true quando non ci sono più pagine da analizzare
    let stoppedEarly = false;    // true se il download incrementale si è fermato su racconti già presenti
    let fullSync = false;
    let storiesDownloaded = 0;
    let storiesFailed = 0;
    let syncStartedAt = 0;
    let dbCountBefore = null;

    const PAGE_WORKERS_FULL = 3; // in modalità completa le pagine si analizzano in parallelo
    const STORY_WORKERS = 5;

    const btnSync = document.getElementById('btnSync');
    const chkFullSync = document.getElementById('chkFullSync');
    const progressContainer = document.getElementById('progressContainer');
    const progressBar = document.getElementById('progressBar');

    btnSync.addEventListener('click', () => {
        if (isSyncing) {
            stopSync();
        } else {
            startSync();
        }
    });

    window.addEventListener('beforeunload', () => { if(isSyncing) stopSync(); });

    const sleep = ms => new Promise(r => setTimeout(r, ms));

    function updateProgressUI() {
        let pageText = `Pagine analizzate: ${pagesProcessed} / ${maxPages}`;
        if (stoppedEarly) pageText = `Pagine analizzate: ${pagesProcessed} (raggiunti i racconti già scaricati)`;
        document.getElementById('pageProgressText').innerText = pageText;
        document.getElementById('storyProgressText').innerText = `Racconti scaricati (nuovi/aggiornati): ${storiesDownloaded}`;
        let pct = maxPages > 0 ? Math.min(100, (pagesProcessed / maxPages) * 100) : 0;
        if (pagesDone && storyQueue.length === 0) pct = 100;
        progressBar.style.width = pct + '%';
    }

    function stopSync() {
        isSyncing = false;
        if (abortController) abortController.abort();
        btnSync.innerText = 'Avvia Download';
        btnSync.classList.remove('danger');
        btnSync.classList.add('primary');
        chkFullSync.disabled = false;
        progressContainer.style.display = 'none'; // la barra serve solo durante il download
        fetchDbCount(); // Aggiorna il contatore finale a fine download/interruzione
    }

    async function getDbTotal() {
        try {
            const res = await fetch('?api=get_count');
            const data = await res.json();
            return Number.isInteger(data.total) ? data.total : null;
        } catch (e) {
            return null;
        }
    }

    function formatDuration(ms) {
        const sec = Math.round(ms / 1000);
        if (sec < 60) return `${sec} s`;
        return `${Math.floor(sec / 60)} min ${sec % 60} s`;
    }

    // Riepilogo finale del download in una finestra SweetAlert2 (se la libreria non è caricata, usa alert)
    function showSyncSummary(dbCountAfter) {
        const fmt = n => (n === null || n === undefined) ? '—' : n.toLocaleString('it-IT');
        const pagesText = stoppedEarly
            ? `${fmt(pagesProcessed)} su ${fmt(maxPages)}`
            : `${fmt(pagesProcessed)} su ${fmt(maxPages)} (tutte)`;
        const added = (dbCountBefore !== null && dbCountAfter !== null) ? dbCountAfter - dbCountBefore : null;

        let note = '';
        if (stoppedEarly) note = 'Analisi fermata alla prima pagina con racconti già scaricati.';
        else if (fullSync) note = 'Analisi completa di tutte le pagine.';

        const rows = [
            ['Modalità', fullSync ? 'Completa' : 'Incrementale'],
            ['Pagine analizzate', pagesText],
            ['Racconti scaricati (nuovi/aggiornati)', fmt(storiesDownloaded)],
            ['Download non riusciti', fmt(storiesFailed)],
            ['Racconti aggiunti al database', fmt(added)],
            ['Totale racconti nel database', fmt(dbCountAfter)],
            ['Durata', formatDuration(Date.now() - syncStartedAt)],
        ];

        if (typeof Swal === 'undefined') {
            alert(rows.map(r => `${r[0]}: ${r[1]}`).join('\n'));
            return;
        }

        const esc = t => String(t).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
        Swal.fire({
            icon: storiesFailed > 0 ? 'warning' : (storiesDownloaded > 0 ? 'success' : 'info'),
            title: storiesDownloaded > 0 ? 'Download completato' : 'Nessun nuovo racconto',
            html: '<table class="sync-stats">'
                + rows.map(r => `<tr><td>${esc(r[0])}</td><td>${esc(r[1])}</td></tr>`).join('')
                + '</table>'
                + (note ? `<div class="sync-stats-note">${esc(note)}</div>` : ''),
            confirmButtonText: 'OK',
            confirmButtonColor: getComputedStyle(document.documentElement).getPropertyValue('--primary').trim() || '#d63384',
        });
    }

    async function startSync() {
        isSyncing = true;
        abortController = new AbortController();
        storyQueue = [];
        nextPage = 1;
        pagesProcessed = 0;
        pagesDone = false;
        stoppedEarly = false;
        storiesDownloaded = 0;
        storiesFailed = 0;
        syncStartedAt = Date.now();
        fullSync = chkFullSync.checked;

        btnSync.innerText = 'Interrompi Download';
        btnSync.classList.remove('primary');
        btnSync.classList.add('danger');
        chkFullSync.disabled = true;
        progressContainer.style.display = 'block';

        try {
            dbCountBefore = await getDbTotal();
            const resPage = await fetch('?api=get_max_pages', { signal: abortController.signal });
            const dataPage = await resPage.json();
            maxPages = dataPage.max_pages;
            updateProgressUI();

            // Modalità incrementale: le pagine (dalla più recente) si analizzano una alla volta,
            // così ci si può fermare appena si incontra un racconto già scaricato.
            const pageWorkerCount = fullSync ? PAGE_WORKERS_FULL : 1;
            const pageWorkers = [];
            for (let i = 0; i < pageWorkerCount; i++) pageWorkers.push(pageWorker());
            const pagesFinished = Promise.all(pageWorkers).then(() => { pagesDone = true; updateProgressUI(); });

            const storyWorkers = [];
            for (let i = 0; i < STORY_WORKERS; i++) storyWorkers.push(storyWorker());

            await Promise.all([pagesFinished, ...storyWorkers]);

            if (isSyncing) {
                stopSync();
                showSyncSummary(await getDbTotal());
                reloadGrid();
            }

        } catch (e) {
            if (e.name === 'AbortError') console.log("Download interrotto dall'utente.");
            else console.error("Errore durante il sync:", e);
        }
    }

    async function pageWorker() {
        while (isSyncing && !stoppedEarly && nextPage <= maxPages) {
            const p = nextPage++;
            try {
                const res = await fetch(`?api=fetch_page&p=${p}`, { signal: abortController.signal });
                const json = await res.json();
                if (json.urls) storyQueue.push(...json.urls);
                pagesProcessed++;
                if (!fullSync && json.found_existing) stoppedEarly = true;
                updateProgressUI();
            } catch (e) {
                if (e.name === 'AbortError') return;
                console.error(`Errore nell'analisi della pagina ${p}:`, e);
            }
        }
    }

    async function storyWorker() {
        while (isSyncing) {
            if (storyQueue.length > 0) {
                const url = storyQueue.shift();
                try {
                    const res = await fetch(`?api=fetch_story&url=${encodeURIComponent(url)}`, { signal: abortController.signal });
                    const json = await res.json();
                    if (json.success) storiesDownloaded++;
                    else storiesFailed++;
                } catch (e) {
                    if (e.name === 'AbortError') return;
                    storiesFailed++;
                    console.error('Errore nel download del racconto:', e);
                }
                updateProgressUI();
            } else if (pagesDone) {
                return;
            } else {
                await sleep(300);
            }
        }
    }

    // Caricamento iniziale
    loadStories();
</script>
</body>
</html>