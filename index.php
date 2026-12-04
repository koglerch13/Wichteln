<?php

/**
 * Secret Santa without accounts and without storage.
 *
 * The organizer enters a group name and the participants; everything about the
 * group is then packed into the links themselves, encrypted and signed with
 * SECRET. Nothing is ever written to disk.
 *
 * Every group has three kinds of link, all carrying the complete group:
 *
 *   - the organizer link, which lists all the others and never the draw;
 *   - one shared link, where each participant picks their own name;
 *   - one personal link per participant, which only ever shows that person.
 *     It starts with the person's name (/anna/<token>) so a list of
 *     them can be told apart at a glance, and that name is part of what the
 *     link's signature covers: put another name in front and the link fails.
 *
 * Who draws whom is derived from SECRET and a random group id, using a PRNG
 * and shuffle defined below rather than PHP's own: shuffle() and mt_rand() are
 * not guaranteed to produce the same sequence across PHP versions, and a host
 * upgrade in December must not quietly re-draw every group.
 *
 * This file, style.css, fonts/ and .htaccess are the whole installation.
 *
 * Deliberately sticks to PHP 7.0 syntax and to functions that are always
 * compiled in (hash, pcre, date) — no sodium, openssl or mbstring required.
 */

ini_set('display_errors', '0');

// The one key everything is encrypted and signed with. It lives here on
// purpose, so deploying is nothing but copying the files: no environment
// variable, no config file, no build step. Changing it invalidates every link
// ever handed out, and anyone who has it can read and forge links.
const SECRET = '6dce068a8325549dd38e13dfe18713d95b1abbd4941e1b94cf43892a5d4ae93e';

// Expiry dates are calendar days in this zone; a link works until the end of
// its expiry day.
const TIMEZONE = 'Europe/Vienna';

const MIN_PARTICIPANTS = 3;
const MAX_PARTICIPANTS = 50;
const MAX_NAME_LENGTH  = 40;
const MAX_GROUP_LENGTH = 60;
const MAX_EXPIRY_DAYS  = 365;

// The first byte of every link. Bump it whenever the link format or the draw
// changes, and keep the old code path for links already out there.
const FORMAT_VERSION = 1;

const KIND_SHARED    = 0;
const KIND_PERSONAL  = 1;
const KIND_ORGANIZER = 2;

const ID_BYTES  = 8;
const IV_BYTES  = 12;
const TAG_BYTES = 12;

/**
 * Every piece of human-readable text. Adding a language means adding one more
 * entry to STRINGS; nothing else here contains language.
 *
 * Not called Locale: the intl extension already declares a global class of
 * that name.
 */
final class Texts
{
    const FALLBACK = 'en';

    const STRINGS = array(
        'en' => array(
            'lang'               => 'en',
            'locale'             => 'en_US',
            'switch_to'          => 'de',
            'switch_label'       => 'Deutsch',
            'date'               => '{month} {day}, {year}',
            'months'             => array('January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'),
            'app'                => 'Secret Santa',
            'create_title'       => 'Who’s in?',
            'create_intro'       => 'Enter everyone taking part. You get links to share with the group — no sign-up, no emails.',
            'group_label'        => 'Group name',
            'group_placeholder'  => 'Christmas 2026',
            'names_label'        => 'Participants',
            'names_hint'         => '{min} to {max} people.',
            'person_n'           => 'Participant {n}',
            'add_person'         => 'Add person',
            'remove_person'      => 'Remove',
            'expiry_label'       => 'Links valid until',
            'create_button'      => 'Create group',
            'err_heading'        => 'Please check your input:',
            'err_count'          => 'Enter between {min} and {max} participants.',
            'err_name_long'      => '“{name}” is too long (at most {max} characters).',
            'err_duplicate'      => '“{name}” appears more than once. Add a last name or initial to tell them apart.',
            'err_group_long'     => 'The group name is too long (at most {max} characters).',
            'err_expiry'         => 'Choose a date between tomorrow and {date}.',
            'organizer_title'    => 'Organizer page',
            'organizer_intro'    => 'Bookmark this page or save its link — it is the only way back to the links below. Keep it to yourself: it contains everyone’s personal link.',
            'organizer_link'     => 'Link to this page',
            'shared_heading'     => 'One link for everyone',
            'shared_intro'       => 'Send this to the whole group. Everyone opens the same link and picks their own name.',
            'personal_heading'   => 'Personal links',
            'personal_intro'     => 'Or send each person their own link. It only ever shows that person’s match, and they still confirm their name first.',
            'link_for'           => 'Link for {name}',
            'copy'               => 'Copy',
            'copy_all'           => 'Copy all personal links',
            'copied'             => 'Copied!',
            'share'              => 'Share',
            'share_shared'       => 'Secret Santa: open the link and pick your own name.',
            'share_personal'     => '{name}, here is your Secret Santa link:',
            'participants'       => 'Participants',
            'organizer_warning'  => 'The group can’t be changed later. If someone is missing, create a new group — that also means a completely new draw.',
            'valid_until'        => 'The links work until {date}.',
            'who_title'          => 'Who are you?',
            'who_intro'          => 'Pick your own name to see who you’re giving a gift to.',
            'confirm_title'      => 'Are you {name}?',
            'confirm_intro'      => 'Only continue if you really are {name} — otherwise you spoil the surprise.',
            'confirm_personal'   => 'This link was made for {name}. Only continue if that’s you — otherwise you spoil the surprise.',
            'confirm_yes'        => 'Yes, I’m {name}',
            'confirm_no'         => 'No, go back',
            'confirm_not_me'     => 'No, that’s not me',
            'wrong_title'        => 'Not your link',
            'wrong_text'         => 'This link is meant for {name}. Ask the organizer for your own link.',
            'reveal_lead'        => '{name}, you’re giving a gift to …',
            'me'                 => 'me',
            'psst'               => 'psst',
            'reveal_note'        => 'Keep it secret! You can open the link again until {date}.',
            'invalid_title'      => 'Invalid link',
            'invalid_text'       => 'This link is incomplete or was changed. Ask the organizer to send it again.',
            'expired_title'      => 'Link expired',
            'expired_text'       => 'This group expired on {date}.',
            'notfound_title'     => 'Page not found',
            'notfound_text'      => 'There is nothing here.',
            'new_group'          => 'Create a new group',
            'seo_title'          => 'Secret Santa generator – free, no sign-up',
            'seo_description'    => 'Draw names for Secret Santa with family, friends or at work: enter the names, share the links, done. Everyone sees only their own match – no sign-up, no emails, nothing stored.',
            'howto_heading'      => 'How it works',
            'steps'              => array(
                array('Enter the names', 'Add everyone taking part, from 3 to 50 people.'),
                array('Share the links', 'Send one link to the whole group, or each person their own – by WhatsApp, Signal or email.'),
                array('Peek in secret', 'Everyone sees only who they are giving a gift to. Nobody draws themselves, and whoever set it up doesn’t find out either.'),
            ),
            'faq_heading'        => 'Questions',
            'faq'                => array(
                array('Is it really free?', 'Yes. No account, no ads, no email addresses.'),
                array('Where are our names stored?', 'Nowhere. Everything is encrypted into the links themselves; the server keeps nothing.'),
                array('Can the organizer take part?', 'Yes. The organizer page only lists the links and never shows the draw.'),
                array('What if someone is missing?', 'Just create a new group. That draws everyone again, so send out the new links afterwards.'),
            ),
        ),
        'de' => array(
            'lang'               => 'de',
            'locale'             => 'de_AT',
            'switch_to'          => 'en',
            'switch_label'       => 'English',
            'date'               => '{day}. {month} {year}',
            'months'             => array('Jänner', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'),
            'app'                => 'Wichteln',
            'create_title'       => 'Wer ist dabei?',
            'create_intro'       => 'Trag alle ein, die mitmachen. Du bekommst Links für die Gruppe — ohne Anmeldung, ohne E-Mails.',
            'group_label'        => 'Name der Gruppe',
            'group_placeholder'  => 'Weihnachten 2026',
            'names_label'        => 'Teilnehmer:innen',
            'names_hint'         => '{min} bis {max} Personen.',
            'person_n'           => 'Teilnehmer:in {n}',
            'add_person'         => 'Person hinzufügen',
            'remove_person'      => 'Entfernen',
            'expiry_label'       => 'Links gültig bis',
            'create_button'      => 'Gruppe erstellen',
            'err_heading'        => 'Bitte überprüfe deine Eingaben:',
            'err_count'          => 'Gib zwischen {min} und {max} Teilnehmer:innen ein.',
            'err_name_long'      => '„{name}“ ist zu lang (höchstens {max} Zeichen).',
            'err_duplicate'      => '„{name}“ kommt mehrfach vor. Ergänze einen Nachnamen oder eine Initiale.',
            'err_group_long'     => 'Der Gruppenname ist zu lang (höchstens {max} Zeichen).',
            'err_expiry'         => 'Wähle ein Datum zwischen morgen und dem {date}.',
            'organizer_title'    => 'Organisationsseite',
            'organizer_intro'    => 'Setz dir ein Lesezeichen oder speichere den Link — nur so kommst du wieder zu den Links unten. Behalte ihn für dich: Er enthält die persönlichen Links aller.',
            'organizer_link'     => 'Link zu dieser Seite',
            'shared_heading'     => 'Ein Link für alle',
            'shared_intro'       => 'Schick diesen Link an die ganze Gruppe. Alle öffnen denselben Link und wählen dort ihren eigenen Namen.',
            'personal_heading'   => 'Persönliche Links',
            'personal_intro'     => 'Oder schick allen ihren eigenen Link. Er zeigt nur das Ergebnis dieser einen Person, und auch dort muss der Name zuerst bestätigt werden.',
            'link_for'           => 'Link für {name}',
            'copy'               => 'Kopieren',
            'copy_all'           => 'Alle persönlichen Links kopieren',
            'copied'             => 'Kopiert!',
            'share'              => 'Teilen',
            'share_shared'       => 'Wichteln: Öffne den Link und wähl deinen eigenen Namen.',
            'share_personal'     => '{name}, hier ist dein Wichtel-Link:',
            'participants'       => 'Teilnehmer:innen',
            'organizer_warning'  => 'Die Gruppe lässt sich später nicht mehr ändern. Fehlt jemand, erstelle eine neue Gruppe — dann wird auch komplett neu ausgelost.',
            'valid_until'        => 'Die Links funktionieren bis zum {date}.',
            'who_title'          => 'Wer bist du?',
            'who_intro'          => 'Wähle deinen eigenen Namen, um zu sehen, wen du beschenkst.',
            'confirm_title'      => 'Bist du {name}?',
            'confirm_intro'      => 'Mach nur weiter, wenn du wirklich {name} bist — sonst verdirbst du dir die Überraschung.',
            'confirm_personal'   => 'Dieser Link ist für {name}. Mach nur weiter, wenn du das bist — sonst verdirbst du dir die Überraschung.',
            'confirm_yes'        => 'Ja, ich bin {name}',
            'confirm_no'         => 'Nein, zurück',
            'confirm_not_me'     => 'Nein, das bin ich nicht',
            'wrong_title'        => 'Nicht dein Link',
            'wrong_text'         => 'Dieser Link ist für {name}. Bitte die Person, die die Gruppe erstellt hat, um deinen eigenen Link.',
            'reveal_lead'        => '{name}, du beschenkst …',
            'me'                 => 'ich',
            'psst'               => 'psst',
            'reveal_note'        => 'Nicht verraten! Du kannst den Link bis zum {date} jederzeit wieder öffnen.',
            'invalid_title'      => 'Ungültiger Link',
            'invalid_text'       => 'Dieser Link ist unvollständig oder wurde verändert. Bitte die Person, die die Gruppe erstellt hat, ihn noch einmal zu schicken.',
            'expired_title'      => 'Link abgelaufen',
            'expired_text'       => 'Diese Gruppe ist am {date} abgelaufen.',
            'notfound_title'     => 'Seite nicht gefunden',
            'notfound_text'      => 'Hier gibt es nichts.',
            'new_group'          => 'Neue Gruppe erstellen',
            'seo_title'          => 'Wichteln online auslosen – kostenlos & ohne Anmeldung',
            'seo_description'    => 'Wichtel-Generator für Familie, Freunde und Büro: Namen eintragen, Links teilen, fertig. Alle sehen nur ihr eigenes Wichtelkind – ohne Anmeldung, ohne E-Mails, ohne gespeicherte Daten.',
            'howto_heading'      => 'So funktioniert’s',
            'steps'              => array(
                array('Namen eintragen', 'Trag alle ein, die mitmachen – von 3 bis 50 Personen.'),
                array('Links teilen', 'Schick einen Link an die ganze Gruppe oder allen ihren eigenen – per WhatsApp, Signal oder E-Mail.'),
                array('Geheim nachsehen', 'Alle sehen nur, wen sie selbst beschenken. Niemand zieht sich selbst, und auch wer die Gruppe erstellt, erfährt nichts.'),
            ),
            'faq_heading'        => 'Fragen',
            'faq'                => array(
                array('Ist das wirklich kostenlos?', 'Ja. Kein Konto, keine Werbung, keine E-Mail-Adressen.'),
                array('Wo werden unsere Namen gespeichert?', 'Nirgends. Alles steckt verschlüsselt in den Links selbst; auf dem Server wird nichts abgelegt.'),
                array('Kann die Person, die organisiert, mitmachen?', 'Ja. Die Organisationsseite zeigt nur die Links, nie die Auslosung.'),
                array('Was, wenn jemand fehlt?', 'Erstelle einfach eine neue Gruppe. Dabei wird komplett neu ausgelost, schick danach also die neuen Links.'),
            ),
        ),
    );
}


// --- Language ---------------------------------------------------------------

/**
 * An explicit ?lang= (or the hidden field every form carries) wins; otherwise
 * the browser's Accept-Language decides. Shared and personal links never carry
 * a language, so every participant sees their own.
 */
function detect_language()
{
    foreach (array($_POST, $_GET) as $source) {
        if (isset($source['lang']) && is_string($source['lang']) && isset(Texts::STRINGS[$source['lang']])) {
            return array($source['lang'], true);
        }
    }

    $header = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? (string) $_SERVER['HTTP_ACCEPT_LANGUAGE'] : '';
    $best = Texts::FALLBACK;
    $bestQ = 0.0;
    foreach (explode(',', $header) as $part) {
        if (!preg_match('/^\s*([a-z]{1,8})(?:-[a-z0-9]{1,8})*\s*(?:;\s*q\s*=\s*([0-9.]+))?\s*$/i', $part, $m)) {
            continue;
        }
        $code = strtolower($m[1]);
        $q = isset($m[2]) ? (float) $m[2] : 1.0;
        if (isset(Texts::STRINGS[$code]) && $q > $bestQ) {
            $best = $code;
            $bestQ = $q;
        }
    }
    return array($best, false);
}

function t($key, $vars = array())
{
    $text = Texts::STRINGS[$GLOBALS['lang']][$key];
    $pairs = array();
    foreach ($vars as $name => $value) {
        $pairs['{' . $name . '}'] = $value;
    }
    return strtr($text, $pairs);
}

function format_day($day)
{
    $parts = explode('-', gmdate('Y-n-j', $day * 86400));
    $months = Texts::STRINGS[$GLOBALS['lang']]['months'];
    return t('date', array('day' => $parts[2], 'month' => $months[$parts[1] - 1], 'year' => $parts[0]));
}


// --- Dates ------------------------------------------------------------------
//
// Dates are handled as whole days since 1970-01-01, which is also how the
// expiry is stored in a link: two bytes, good until the year 2149.

function today()
{
    $now = new DateTime('now', new DateTimeZone(TIMEZONE));
    return parse_day($now->format('Y-m-d'));
}

/** @return int|null */
function parse_day($ymd)
{
    $date = DateTime::createFromFormat('!Y-m-d', (string) $ymd, new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d') !== $ymd) {
        return null;
    }
    return intdiv($date->getTimestamp(), 86400);
}

function iso_day($day)
{
    return gmdate('Y-m-d', $day * 86400);
}

/** The next January 31st that is at least two weeks away. */
function default_expiry()
{
    $today = today();
    $year = (int) gmdate('Y', $today * 86400);
    $day = parse_day($year . '-01-31');
    if ($day < $today + 14) {
        $day = parse_day(($year + 1) . '-01-31');
    }
    return min($day, $today + MAX_EXPIRY_DAYS);
}


// --- Link format ------------------------------------------------------------
//
//     version (1) | iv (12) | ciphertext | tag (12)
//
// The plaintext is
//
//     kind (1) | person (1) | group id (8) | expiry day (2) | group name \n names…
//
// with names separated by newlines — names cannot contain one. The ciphertext
// is the plaintext XORed with an HMAC-SHA256 keystream; the tag is a truncated
// HMAC over everything before it, so a link changed in any way is rejected.
//
// The iv is derived from the plaintext rather than random. The same link then
// comes out every time, which is what lets the organizer page show the very
// links that were sent out, however often it is opened.
//
// A personal link is <name>/<token>. The tag also covers that name, as the
// link's prefix, so the readable part cannot be swapped for someone else's
// and a personal token does not work without it. Shared and organizer links
// have no prefix, which is the same as an empty one.

/**
 * Common accented letters, spelled out the way people would type them. Changing
 * this table changes slugs, and so breaks personal links already sent out.
 */
const TRANSLITERATION = array(
    'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
    'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ẞ' => 'ss',
    'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae',
    'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Å' => 'a', 'Æ' => 'ae',
    'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
    'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
    'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o', 'œ' => 'oe',
    'Ó' => 'o', 'Ò' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ø' => 'o', 'Œ' => 'oe',
    'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u',
    'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'Ç' => 'c', 'Ć' => 'c', 'Č' => 'c',
    'š' => 's', 'ś' => 's', 'Š' => 's', 'Ś' => 's', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z', 'Ž' => 'z', 'Ź' => 'z', 'Ż' => 'z',
    'ñ' => 'n', 'ń' => 'n', 'Ñ' => 'n', 'Ń' => 'n', 'ł' => 'l', 'Ł' => 'l', 'đ' => 'd', 'Đ' => 'd',
    'ý' => 'y', 'ÿ' => 'y', 'Ý' => 'y', 'ř' => 'r', 'Ř' => 'r', 'ę' => 'e', 'Ę' => 'e', 'ą' => 'a', 'Ą' => 'a',
);

/**
 * The readable part in front of a personal link: "Jürgen Müller" becomes
 * "juergen-mueller". Letters with no spelling above, such as Greek or
 * Cyrillic, are kept and end up percent-encoded in the URL. Applying it to a
 * slug gives the same slug, so it also normalizes what arrives in a URL.
 */
function person_slug($name)
{
    $name = fold_case(strtolower(strtr($name, TRANSLITERATION)));
    $slug = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', $name), '-');
    return $slug === '' ? 'link' : $slug;
}

function subkey($purpose)
{
    return hash_hmac('sha256', $purpose, SECRET, true);
}

function keystream($iv, $length)
{
    $key = subkey('encrypt');
    $stream = '';
    for ($block = 0; strlen($stream) < $length; $block++) {
        $stream .= hash_hmac('sha256', $iv . pack('N', $block), $key, true);
    }
    return substr($stream, 0, $length);
}

function tag($prefix, $body)
{
    return substr(hash_hmac('sha256', pack('n', strlen($prefix)) . $prefix . $body, subkey('sign'), true), 0, TAG_BYTES);
}

/** The path of a link below BASE, without a leading slash. */
function link_path($group, $kind, $person = 0)
{
    $prefix = $kind === KIND_PERSONAL ? person_slug($group['names'][$person]) : '';
    $token = seal($group, $kind, $person, $prefix);
    return $prefix === '' ? $token : rawurlencode($prefix) . '/' . $token;
}

function seal($group, $kind, $person, $prefix)
{
    $plain = chr($kind) . chr($person) . $group['id'] . pack('n', $group['expiry'])
        . $group['name'] . "\n" . implode("\n", $group['names']);
    $iv = substr(hash_hmac('sha256', $plain, subkey('iv'), true), 0, IV_BYTES);
    $body = chr(FORMAT_VERSION) . $iv . ($plain ^ keystream($iv, strlen($plain)));
    return rtrim(strtr(base64_encode($body . tag($prefix, $body)), '+/', '-_'), '=');
}

/** @return array|null  the group, plus the link's kind and person */
function open_token($token, $prefix)
{
    if (!preg_match('/^[A-Za-z0-9_-]{20,4000}$/', $token)) {
        return null;
    }
    $raw = base64_decode(strtr($token, '-_', '+/'), true);
    if ($raw === false || strlen($raw) < 1 + IV_BYTES + 4 + ID_BYTES + TAG_BYTES || ord($raw[0]) !== FORMAT_VERSION) {
        return null;
    }

    $body = substr($raw, 0, -TAG_BYTES);
    $tag = substr($raw, -TAG_BYTES);
    if (!hash_equals(tag($prefix, $body), $tag)) {
        return null;
    }

    $iv = substr($body, 1, IV_BYTES);
    $cipher = substr($body, 1 + IV_BYTES);
    $plain = $cipher ^ keystream($iv, strlen($cipher));

    $expiry = unpack('n', substr($plain, 2 + ID_BYTES, 2));
    $lines = explode("\n", substr($plain, 4 + ID_BYTES));
    $group = array(
        'kind'   => ord($plain[0]),
        'person' => ord($plain[1]),
        'id'     => substr($plain, 2, ID_BYTES),
        'expiry' => $expiry[1],
        'name'   => array_shift($lines),
        'names'  => $lines,
    );
    if (count($group['names']) < MIN_PARTICIPANTS || $group['person'] >= count($group['names'])) {
        return null;
    }
    return $group;
}


// --- The draw ---------------------------------------------------------------

/**
 * Shuffles the participants with a PRNG seeded from the group id, then has
 * everyone give to the next person in the shuffled order. One closed circle:
 * nobody draws themselves, and nobody is left out.
 *
 * @return int[]  giver index => receiver index
 */
function draw($id, $count)
{
    $random = new DrawRandom(hash_hmac('sha256', $id, subkey('draw'), true));

    $order = range(0, $count - 1);
    for ($i = $count - 1; $i > 0; $i--) {
        $j = $random->below($i + 1);
        $swap = $order[$i];
        $order[$i] = $order[$j];
        $order[$j] = $swap;
    }

    $receiver = array();
    for ($k = 0; $k < $count; $k++) {
        $receiver[$order[$k]] = $order[($k + 1) % $count];
    }
    return $receiver;
}

/** HMAC-SHA256 in counter mode. Identical output on every PHP version. */
final class DrawRandom
{
    private $key;
    private $block = 0;
    private $buffer = '';

    public function __construct($key)
    {
        $this->key = $key;
    }

    /** A uniform integer in [0, $limit), by rejection sampling 24-bit values. */
    public function below($limit)
    {
        $range = 1 << 24;
        $ceiling = $range - ($range % $limit);
        do {
            $bytes = $this->bytes(3);
            $value = (ord($bytes[0]) << 16) | (ord($bytes[1]) << 8) | ord($bytes[2]);
        } while ($value >= $ceiling);
        return $value % $limit;
    }

    private function bytes($n)
    {
        while (strlen($this->buffer) < $n) {
            $this->buffer .= hash_hmac('sha256', pack('N', $this->block++), $this->key, true);
        }
        $out = substr($this->buffer, 0, $n);
        $this->buffer = (string) substr($this->buffer, $n);
        return $out;
    }
}


// --- Input ------------------------------------------------------------------

/** Trims, drops control characters and collapses inner whitespace. */
function clean_text($text)
{
    $text = is_string($text) ? $text : '';
    if (!preg_match('//u', $text)) {
        return '';
    }
    $text = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text);
    return trim($text);
}

function text_length($text)
{
    return preg_match_all('/./su', $text);
}

function fold_case($text)
{
    return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
}

/** The form exactly as submitted, one entry per name field, empty ones too. */
function posted_form()
{
    $names = array();
    if (isset($_POST['names']) && is_array($_POST['names'])) {
        foreach (array_slice($_POST['names'], 0, MAX_PARTICIPANTS + 10) as $name) {
            $names[] = clean_text($name);
        }
    }
    return array(
        'group'   => clean_text(isset($_POST['group']) ? $_POST['group'] : ''),
        'names'   => $names,
        'expires' => isset($_POST['expires']) && is_string($_POST['expires']) ? $_POST['expires'] : '',
    );
}

/** @return array  [group, errors] */
function validate_form($form)
{
    $names = array_values(array_filter($form['names'], 'strlen'));

    $errors = array();
    if (text_length($form['group']) > MAX_GROUP_LENGTH) {
        $errors[] = t('err_group_long', array('max' => MAX_GROUP_LENGTH));
    }
    if (count($names) < MIN_PARTICIPANTS || count($names) > MAX_PARTICIPANTS) {
        $errors[] = t('err_count', array('min' => MIN_PARTICIPANTS, 'max' => MAX_PARTICIPANTS));
    }
    $seen = array();
    foreach ($names as $name) {
        if (text_length($name) > MAX_NAME_LENGTH) {
            $errors[] = t('err_name_long', array('name' => $name, 'max' => MAX_NAME_LENGTH));
        }
        $folded = fold_case($name);
        if (isset($seen[$folded]) && $seen[$folded] === 1) {
            $errors[] = t('err_duplicate', array('name' => $name));
        }
        $seen[$folded] = isset($seen[$folded]) ? $seen[$folded] + 1 : 1;
    }

    $today = today();
    $expiry = parse_day($form['expires']);
    if ($expiry === null || $expiry <= $today || $expiry > $today + MAX_EXPIRY_DAYS) {
        $errors[] = t('err_expiry', array('date' => format_day($today + MAX_EXPIRY_DAYS)));
    }

    $group = array('id' => random_bytes(ID_BYTES), 'expiry' => $expiry, 'name' => $form['group'], 'names' => $names);
    return array($group, $errors);
}


// --- Output -----------------------------------------------------------------

function h($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** An internal URL, keeping an explicitly chosen language. */
function url($path = '', $lang = null)
{
    $url = BASE . '/' . $path;
    if ($lang === null && $GLOBALS['langExplicit']) {
        $lang = $GLOBALS['lang'];
    }
    return $lang === null ? $url : $url . '?lang=' . rawurlencode($lang);
}

function absolute_url($path)
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host . BASE . '/' . $path;
}

/** The hidden field every form carries, so a chosen language survives a POST. */
function lang_field()
{
    return $GLOBALS['langExplicit'] ? '<input type="hidden" name="lang" value="' . h($GLOBALS['lang']) . '">' : '';
}

// Decoration, inline so it can take its colours from the stylesheet. All of it
// is aria-hidden: nothing here carries meaning.

const SPRIG = '<svg class="sprig" viewBox="0 0 64 40" aria-hidden="true"><path class="stem" d="M4 34C20 30 36 22 58 6"/><g class="leaves"><ellipse cx="18" cy="26" rx="8" ry="3" transform="rotate(-40 18 26)"/><ellipse cx="22" cy="33" rx="8" ry="3" transform="rotate(10 22 33)"/><ellipse cx="34" cy="17" rx="8" ry="3" transform="rotate(-50 34 17)"/><ellipse cx="39" cy="25" rx="8" ry="3"/><ellipse cx="48" cy="9" rx="7" ry="2.6" transform="rotate(-60 48 9)"/></g><g class="berries"><circle cx="10" cy="30" r="3.2"/><circle cx="14" cy="36" r="2.8"/><circle cx="7" cy="36" r="2.4"/></g></svg>';

const TREES = '<svg class="trees" viewBox="0 0 60 56" aria-hidden="true"><path class="tree-a" d="M17 1L33 34H1Z"/><rect class="trunk" x="14" y="34" width="6" height="7"/><path class="tree-b" d="M41 15L57 48H25Z"/><rect class="trunk" x="38" y="48" width="6" height="7"/></svg>';

const BURST = '<svg viewBox="0 0 60 60" aria-hidden="true"><path d="M59 30L52.8 37.4L53.5 47L44.1 49.4L39 57.6L30 54L21 57.6L15.9 49.4L6.5 47L7.2 37.4L1 30L7.2 22.6L6.5 13L15.9 10.6L21 2.4L30 6L39 2.4L44.1 10.6L53.5 13L52.8 22.6Z"/></svg>';

/**
 * What the start page tells search engines and link previews: a description,
 * one canonical URL per language with its alternates, Open Graph tags and
 * schema.org data mirroring the visible how-to and FAQ.
 */
function seo_head($title, $nonce)
{
    $home = absolute_url('');
    $canonical = $GLOBALS['langExplicit'] ? $home . '?lang=' . t('lang') : $home;
    $description = t('seo_description');
    $strings = Texts::STRINGS[$GLOBALS['lang']];

    $faq = array();
    foreach ($strings['faq'] as $qa) {
        $faq[] = array('@type' => 'Question', 'name' => $qa[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $qa[1]));
    }
    $data = array(
        '@context' => 'https://schema.org',
        '@graph'   => array(
            array(
                '@type'               => 'WebApplication',
                'name'                => t('app'),
                'url'                 => $canonical,
                'description'         => $description,
                'inLanguage'          => t('lang'),
                'applicationCategory' => 'LifestyleApplication',
                'operatingSystem'     => 'Any',
                'isAccessibleForFree' => true,
                'offers'              => array('@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'EUR'),
            ),
            array('@type' => 'FAQPage', 'inLanguage' => t('lang'), 'mainEntity' => $faq),
        ),
    );

    $head = '<meta name="description" content="' . h($description) . '">' . "\n" .
        '<link rel="canonical" href="' . h($canonical) . '">' . "\n";
    foreach (array_keys(Texts::STRINGS) as $code) {
        $head .= '<link rel="alternate" hreflang="' . $code . '" href="' . h($home . '?lang=' . $code) . '">' . "\n";
    }
    return $head .
        '<link rel="alternate" hreflang="x-default" href="' . h($home) . '">' . "\n" .
        '<meta property="og:type" content="website">' . "\n" .
        '<meta property="og:site_name" content="' . h(t('app')) . '">' . "\n" .
        '<meta property="og:title" content="' . h($title) . '">' . "\n" .
        '<meta property="og:description" content="' . h($description) . '">' . "\n" .
        '<meta property="og:url" content="' . h($canonical) . '">' . "\n" .
        '<meta property="og:locale" content="' . h(t('locale')) . '">' . "\n" .
        '<meta property="og:image" content="' . h(absolute_url('og.png')) . '">' . "\n" .
        '<meta property="og:image:width" content="1200">' . "\n" .
        '<meta property="og:image:height" content="630">' . "\n" .
        '<meta name="twitter:card" content="summary_large_image">' . "\n" .
        '<script type="application/ld+json" nonce="' . $nonce . '">' .
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) .
        '</script>' . "\n";
}

/**
 * Emits a complete page. $switchPath is where the language link in the header
 * points; POST-only pages pass the page a participant would land on instead.
 * $class goes on <body>: "night" is the dark reveal page.
 *
 * Only the start page is $indexable. Every other page belongs to one group and
 * its link is private, so search engines are told to keep out.
 */
function page($status, $title, $body, $switchPath = '', $class = '', $indexable = false)
{
    $nonce = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');

    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    if (!$indexable) {
        header('X-Robots-Tag: noindex, nofollow');
    }
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('Vary: Accept-Language');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self' data:; script-src 'nonce-$nonce'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

    $other = t('switch_to');
    $fullTitle = ($indexable || $title === t('app')) ? $title : $title . ' · ' . t('app');

    echo '<!doctype html>', "\n",
        '<html lang="', h(t('lang')), '">', "\n",
        '<head>', "\n",
        '<meta charset="utf-8">', "\n",
        '<meta name="viewport" content="width=device-width, initial-scale=1">', "\n",
        '<title>', h($fullTitle), '</title>', "\n",
        $indexable ? seo_head($fullTitle, $nonce) : '<meta name="robots" content="noindex, nofollow">' . "\n",
        '<meta name="theme-color" content="', $class === 'night' ? '#1f3b2d' : '#f4ecdf', '">', "\n",
        '<link rel="icon" href="', h(BASE), '/favicon.svg" type="image/svg+xml">', "\n",
        '<link rel="apple-touch-icon" href="', h(BASE), '/apple-touch-icon.png">', "\n",
        '<link rel="preload" href="', h(BASE), '/fonts/bricolage-latin-700.woff2" as="font" type="font/woff2" crossorigin>', "\n",
        '<link rel="stylesheet" href="', h(BASE), '/style.css">', "\n",
        '</head>', "\n",
        '<body', $class === '' ? '' : ' class="' . h($class) . '"', '>', "\n",
        '<header class="top">',
            '<a class="brand" href="', h(url()), '">', SPRIG, '<span>', h(t('app')), '</span></a>',
            '<a class="lang" href="', h(url($switchPath, $other)), '" lang="', h($other), '" hreflang="', h($other), '" title="', h(t('switch_label')), '">', h(strtoupper($other)), '</a>',
        '</header>', "\n",
        '<main>', "\n", $body, "\n", '</main>', "\n",
        '<script nonce="', $nonce, '">', SCRIPT, '</script>', "\n",
        '</body>', "\n",
        '</html>', "\n";
    exit;
}

function message_page($status, $title, $text, $switchPath = '')
{
    page($status, $title,
        '<h1>' . h($title) . '</h1>' .
        '<p class="lead">' . h($text) . '</p>' .
        '<p class="actions"><a class="button" href="' . h(url()) . '">' . h(t('new_group')) . '</a></p>',
        $switchPath);
}

function group_heading($group)
{
    return $group['name'] === '' ? '' : '<p class="eyebrow">' . h($group['name']) . '</p>';
}

/** The first character of a name, upper-cased; a whole emoji or accented letter counts as one. */
function initial($name)
{
    if (!preg_match('/^\X/u', $name, $m)) {
        return '';
    }
    return function_exists('mb_strtoupper') ? mb_strtoupper($m[0], 'UTF-8') : strtoupper($m[0]);
}

/** A round initial badge. Its colour follows the person's position, so it is the same on every page. */
function avatar($name, $index, $extraClass = '')
{
    return '<span class="avatar c' . ($index % 4) . ($extraClass === '' ? '' : ' ' . $extraClass) . '" aria-hidden="true">' . h(initial($name)) . '</span>';
}

/**
 * A read-only link field with a copy button; the button stays hidden without
 * JavaScript. $head is shown above the field, in place of a visible label.
 *
 * With $shareText it also gets a share button, which the script reveals only
 * where the browser has a share sheet (navigator.share): phones, Safari on
 * macOS, Edge and Chrome on Windows. Elsewhere copying is the only way.
 */
function copy_field($id, $label, $link, $head = null, $primary = false, $shareTitle = '', $shareText = null)
{
    return '<div class="link-field">' .
        ($head === null
            ? '<label for="' . $id . '" class="visually-hidden">' . h($label) . '</label>'
            : '<label for="' . $id . '" class="link-head">' . $head . '</label>') .
        '<div class="share">' .
            '<input id="' . $id . '" type="text" readonly value="' . h($link) . '">' .
            '<button type="button"' . ($primary ? ' class="primary"' : '') . ' hidden data-copy="' . h($link) . '" data-done="' . h(t('copied')) . '">' . h(t('copy')) . '</button>' .
            ($shareText === null ? '' :
                '<button type="button" hidden data-share="' . h($link) . '" data-title="' . h($shareTitle) . '" data-text="' . h($shareText) . '">' . h(t('share')) . '</button>') .
        '</div>' .
    '</div>';
}


// --- Pages ------------------------------------------------------------------

function create_page($form = null, $errors = array())
{
    // A fresh form is the public start page; one coming back from a POST
    // (add, remove, errors) is somebody's draft.
    $fresh = $form === null;
    if ($fresh) {
        $form = array('group' => '', 'names' => array(), 'expires' => iso_day(default_expiry()));
    }
    $names = array_pad($form['names'], MIN_PARTICIPANTS, '');
    $today = today();

    $errorHtml = '';
    if ($errors) {
        $errorHtml = '<div class="errors" role="alert"><p>' . h(t('err_heading')) . '</p><ul>';
        foreach ($errors as $error) {
            $errorHtml .= '<li>' . h($error) . '</li>';
        }
        $errorHtml .= '</ul></div>';
    }

    // The avatar colours of these rows come from their position in the
    // stylesheet, not from avatar(): rows are added and removed in place.
    $rows = '';
    foreach ($names as $index => $name) {
        $rows .= '<div class="row">' .
            '<span class="avatar" aria-hidden="true">' . h(initial($name)) . '</span>' .
            '<input type="text" name="names[]" value="' . h($name) . '" maxlength="' . MAX_NAME_LENGTH . '" aria-label="' . h(t('person_n', array('n' => $index + 1))) . '">' .
            '<button type="submit" name="op" value="remove-' . $index . '" class="remove" title="' . h(t('remove_person')) . '" aria-label="' . h(t('remove_person')) . '">×</button>' .
        '</div>';
    }

    page($errors ? 422 : 200, $fresh ? t('seo_title') : t('app'),
        '<div class="title-row"><h1>' . h(t('create_title')) . '</h1>' . TREES . '</div>' .
        '<p class="lead">' . h(t('create_intro')) . '</p>' .
        $errorHtml .
        '<form method="post" action="' . h(url()) . '" class="stack">' . lang_field() .
            // Enter in a text field submits with the form's first button; this
            // makes that "create", not "remove the first participant".
            '<button type="submit" name="op" value="create" class="visually-hidden" tabindex="-1" aria-hidden="true"></button>' .
            '<label class="field"><span class="eyebrow">' . h(t('group_label')) . '</span>' .
                '<input type="text" name="group" maxlength="' . MAX_GROUP_LENGTH . '" value="' . h($form['group']) . '" placeholder="' . h(t('group_placeholder')) . '">' .
            '</label>' .
            '<fieldset>' .
                '<legend class="eyebrow">' . h(t('names_label')) . '</legend>' .
                '<div id="rows" class="rows" data-min="' . MIN_PARTICIPANTS . '" data-max="' . MAX_PARTICIPANTS . '" data-label="' . h(t('person_n')) . '">' . $rows . '</div>' .
                '<button type="submit" name="op" value="add" id="add" class="add"' . (count($names) >= MAX_PARTICIPANTS ? ' disabled' : '') . '>+ ' . h(t('add_person')) . '</button>' .
                '<small>' . h(t('names_hint', array('min' => MIN_PARTICIPANTS, 'max' => MAX_PARTICIPANTS))) . '</small>' .
            '</fieldset>' .
            '<label class="field"><span class="eyebrow">' . h(t('expiry_label')) . '</span>' .
                '<input type="date" name="expires" required value="' . h($form['expires']) . '" min="' . iso_day($today + 1) . '" max="' . iso_day($today + MAX_EXPIRY_DAYS) . '">' .
            '</label>' .
            '<button type="submit" name="op" value="create" class="primary wide">' . h(t('create_button')) . '</button>' .
        '</form>' .
        about_section(),
        '', '', $fresh);
}

/** How it works and the FAQ, below the form: for people new to it, and for search engines. */
function about_section()
{
    $strings = Texts::STRINGS[$GLOBALS['lang']];

    $steps = '';
    foreach ($strings['steps'] as $index => $step) {
        $steps .= '<li><span class="avatar c' . ($index % 4) . '" aria-hidden="true">' . ($index + 1) . '</span>' .
            '<div><h3>' . h($step[0]) . '</h3><p>' . h($step[1]) . '</p></div></li>';
    }
    $faq = '';
    foreach ($strings['faq'] as $qa) {
        $faq .= '<details><summary>' . h($qa[0]) . '</summary><p>' . h($qa[1]) . '</p></details>';
    }

    return '<section class="about">' .
            '<h2>' . h(t('howto_heading')) . '</h2>' .
            '<ol class="steps">' . $steps . '</ol>' .
        '</section>' .
        '<section class="about">' .
            '<h2>' . h(t('faq_heading')) . '</h2>' .
            '<div class="faq">' . $faq . '</div>' .
        '</section>';
}

/**
 * Add and remove are real submit buttons, so the form works without
 * JavaScript; with it, the script handles them in the page and they never get
 * here.
 */
function handle_form()
{
    $form = posted_form();
    $op = isset($_POST['op']) && is_string($_POST['op']) ? $_POST['op'] : 'create';

    if ($op === 'add') {
        if (count($form['names']) < MAX_PARTICIPANTS) {
            $form['names'][] = '';
        }
        create_page($form);
    }
    if (preg_match('/^remove-(\d{1,3})$/', $op, $m)) {
        $index = (int) $m[1];
        if (count($form['names']) > MIN_PARTICIPANTS) {
            array_splice($form['names'], $index, 1);
        } elseif (isset($form['names'][$index])) {
            $form['names'][$index] = '';
        }
        create_page($form);
    }

    list($group, $errors) = validate_form($form);
    if ($errors) {
        create_page($form, $errors);
    }

    // Redirect instead of rendering, so reloading the organizer page cannot
    // submit the form again and quietly produce a different draw.
    header('Location: ' . url(link_path($group, KIND_ORGANIZER)), true, 303);
    header('Cache-Control: no-store');
    exit;
}

function organizer_page($path, $group)
{
    // Not offered for the organizer link: it holds everyone's personal link,
    // and a share sheet makes it too easy to send it to the group by mistake.
    $shareTitle = $group['name'] === '' ? t('app') : $group['name'];
    $personal = '';
    $all = array();
    foreach ($group['names'] as $index => $name) {
        $link = absolute_url(link_path($group, KIND_PERSONAL, $index));
        $all[] = $name . ': ' . $link;
        $personal .= copy_field('person-' . $index, $name, $link, avatar($name, $index) . '<span>' . h($name) . '</span>',
            false, $shareTitle, t('share_personal', array('name' => $name)));
    }

    page(200, t('organizer_title'),
        group_heading($group) .
        '<h1>' . h(t('organizer_title')) . '</h1>' .
        '<p class="lead">' . h(t('organizer_intro')) . '</p>' .
        copy_field('organizer', t('organizer_link'), absolute_url($path), '<span class="eyebrow">' . h(t('organizer_link')) . '</span>') .
        '<p class="note">' . h(t('valid_until', array('date' => format_day($group['expiry'])))) . ' ' . h(t('organizer_warning')) . '</p>' .

        '<section class="card">' .
            '<h2>' . h(t('shared_heading')) . '</h2>' .
            '<p class="lead">' . h(t('shared_intro')) . '</p>' .
            copy_field('shared', t('shared_heading'), absolute_url(link_path($group, KIND_SHARED)), null, true, $shareTitle, t('share_shared')) .
        '</section>' .

        '<section class="card">' .
            '<h2>' . h(t('personal_heading')) . '</h2>' .
            '<p class="lead">' . h(t('personal_intro')) . '</p>' .
            '<div class="links">' . $personal . '</div>' .
            '<p class="actions"><button type="button" hidden data-copy="' . h(implode("\n", $all)) . '" data-done="' . h(t('copied')) . '">' . h(t('copy_all')) . '</button></p>' .
        '</section>',
        $path);
}

function pick_page($path, $group)
{
    $buttons = '';
    foreach ($group['names'] as $index => $name) {
        $buttons .= '<button type="submit" name="person" value="' . $index . '" class="person">' .
            avatar($name, $index) . '<span class="name">' . h($name) . '</span>' .
            '<span class="sticker" aria-hidden="true">' . BURST . '<span>' . h(t('me')) . '</span></span>' .
        '</button>';
    }

    page(200, t('who_title'),
        group_heading($group) .
        '<h1>' . h(t('who_title')) . '</h1>' .
        '<p class="lead">' . h(t('who_intro')) . '</p>' .
        '<form method="post" action="' . h(url($path)) . '" class="people">' . lang_field() .
            '<input type="hidden" name="step" value="confirm">' .
            $buttons .
        '</form>' .
        '<p class="note center">' . h(t('valid_until', array('date' => format_day($group['expiry'])))) . '</p>',
        $path);
}

function confirm_page($path, $group, $person)
{
    $name = $group['names'][$person];
    $personal = $group['kind'] === KIND_PERSONAL;

    // From the shared link, "no" goes back to the list of names. A personal
    // link has no list to go back to, so it explains instead.
    $no = $personal
        ? '<button type="submit" name="step" value="not-me">' . h(t('confirm_not_me')) . '</button>'
        : '<a class="button" href="' . h(url($path)) . '">' . h(t('confirm_no')) . '</a>';

    page(200, t('confirm_title', array('name' => $name)),
        group_heading($group) .
        avatar($name, $person, 'large') .
        '<h1>' . h(t('confirm_title', array('name' => $name))) . '</h1>' .
        '<p class="lead">' . h(t($personal ? 'confirm_personal' : 'confirm_intro', array('name' => $name))) . '</p>' .
        '<form method="post" action="' . h(url($path)) . '" class="actions">' . lang_field() .
            '<input type="hidden" name="person" value="' . $person . '">' .
            '<button type="submit" name="step" value="reveal" class="primary">' . h(t('confirm_yes', array('name' => $name))) . '</button>' .
            $no .
        '</form>',
        $path);
}

function reveal_page($path, $group, $person)
{
    $receiver = draw($group['id'], count($group['names']));
    $to = $receiver[$person];
    $name = $group['names'][$to];

    page(200, t('app'),
        '<div class="confetti" aria-hidden="true">' . str_repeat('<i></i>', 8) . '</div>' .
        '<div class="reveal-head">' .
            group_heading($group) .
            '<p class="reveal-lead">' . h(t('reveal_lead', array('name' => $group['names'][$person]))) . '</p>' .
        '</div>' .
        '<div class="gift">' .
            avatar($name, $to) .
            '<p class="reveal">' . h($name) . '</p>' .
            '<span class="sticker" aria-hidden="true">' . BURST . '<span>' . h(t('psst')) . '</span></span>' .
        '</div>' .
        '<p class="note center">' . h(t('reveal_note', array('date' => format_day($group['expiry'])))) . '</p>' .
        TREES,
        $path, 'night');
}

/** $path is <token>, or <name>/<token> for a personal link. */
function handle_link($path)
{
    $parts = explode('/', $path);
    $prefix = count($parts) === 2 ? person_slug(rawurldecode($parts[0])) : '';
    $group = open_token(end($parts), $prefix);
    if ($group === null) {
        message_page(404, t('invalid_title'), t('invalid_text'));
    }
    if (today() > $group['expiry']) {
        message_page(410, t('expired_title'), t('expired_text', array('date' => format_day($group['expiry']))));
    }

    if ($group['kind'] === KIND_ORGANIZER) {
        organizer_page($path, $group);
    }

    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $step = $isPost && isset($_POST['step']) ? $_POST['step'] : '';

    if ($group['kind'] === KIND_PERSONAL) {
        // The person comes from the link itself; nothing posted can change it.
        $person = $group['person'];
        if ($step === 'reveal') {
            reveal_page($path, $group, $person);
        }
        if ($step === 'not-me') {
            message_page(200, t('wrong_title'), t('wrong_text', array('name' => $group['names'][$person])), $path);
        }
        confirm_page($path, $group, $person);
    }

    if ($group['kind'] === KIND_SHARED) {
        $person = isset($_POST['person']) && is_string($_POST['person']) && preg_match('/^\d{1,3}$/', $_POST['person'])
            ? (int) $_POST['person'] : -1;
        if (!$isPost || !isset($group['names'][$person])) {
            pick_page($path, $group);
        }
        if ($step === 'reveal') {
            reveal_page($path, $group, $person);
        }
        confirm_page($path, $group, $person);
    }

    message_page(404, t('invalid_title'), t('invalid_text'));
}

/**
 * Progressive enhancement only: every page works without it.
 *
 * - [data-copy] buttons copy their attribute's text to the clipboard and
 *   briefly show their data-done label.
 * - [data-share] buttons open the system share sheet, where there is one.
 * - The participant rows add and remove fields in place; Enter moves to the
 *   next field or adds one, and pasting several lines fills several fields.
 *   Each row's avatar shows the initial of what is typed.
 */
const SCRIPT = <<<'JS'
(function () {
    function copy(text, done) {
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, function () { fallback(text, done); });
        } else {
            fallback(text, done);
        }
    }
    function fallback(text, done) {
        var area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        try { if (document.execCommand('copy')) { done(); } } catch (e) {}
        document.body.removeChild(area);
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-copy]'), function (button) {
        var label = button.textContent;
        var timer;
        button.hidden = false;
        button.addEventListener('click', function () {
            copy(button.getAttribute('data-copy'), function () {
                button.textContent = button.getAttribute('data-done');
                clearTimeout(timer);
                timer = setTimeout(function () { button.textContent = label; }, 2000);
            });
        });
    });
    // A share sheet where the browser has one; the button stays hidden otherwise.
    Array.prototype.forEach.call(document.querySelectorAll('[data-share]'), function (button) {
        var data = {
            title: button.getAttribute('data-title'),
            text: button.getAttribute('data-text'),
            url: button.getAttribute('data-share')
        };
        if (!navigator.share || !window.isSecureContext || (navigator.canShare && !navigator.canShare(data))) { return; }
        button.hidden = false;
        button.addEventListener('click', function () {
            // Rejected when the sheet is dismissed; nothing to do then.
            navigator.share(data).catch(function () {});
        });
    });
    Array.prototype.forEach.call(document.querySelectorAll('input[readonly]'), function (input) {
        input.addEventListener('focus', function () { input.select(); });
    });

    var rows = document.getElementById('rows');
    if (!rows) { return; }
    var add = document.getElementById('add');
    var min = +rows.getAttribute('data-min');
    var max = +rows.getAttribute('data-max');
    var labelTemplate = rows.getAttribute('data-label');

    function count() { return rows.children.length; }
    function sync() {
        Array.prototype.forEach.call(rows.children, function (row, i) {
            row.querySelector('input').setAttribute('aria-label', labelTemplate.replace('{n}', i + 1));
        });
        add.disabled = count() >= max;
    }
    function setInitial(row) {
        var first = Array.from(row.querySelector('input').value.trim())[0] || '';
        row.querySelector('.avatar').textContent = first.toLocaleUpperCase();
    }
    function insertAfter(row, value) {
        var fresh = rows.firstElementChild.cloneNode(true);
        fresh.querySelector('input').value = value || '';
        setInitial(fresh);
        rows.insertBefore(fresh, row ? row.nextSibling : null);
        sync();
        return fresh;
    }

    add.addEventListener('click', function (event) {
        event.preventDefault();
        if (count() < max) { insertAfter(rows.lastElementChild).querySelector('input').focus(); }
    });

    rows.addEventListener('click', function (event) {
        var button = event.target.closest('.remove');
        if (!button) { return; }
        event.preventDefault();
        var row = button.closest('.row');
        if (count() > min) {
            var neighbour = row.nextElementSibling || row.previousElementSibling;
            rows.removeChild(row);
            neighbour.querySelector('input').focus();
        } else {
            row.querySelector('input').value = '';
            setInitial(row);
            row.querySelector('input').focus();
        }
        sync();
    });

    rows.addEventListener('input', function (event) {
        if (event.target.tagName === 'INPUT') { setInitial(event.target.closest('.row')); }
    });

    rows.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.target.tagName !== 'INPUT') { return; }
        event.preventDefault();
        var row = event.target.closest('.row');
        if (row.nextElementSibling) {
            row.nextElementSibling.querySelector('input').focus();
        } else if (event.target.value.trim() !== '' && count() < max) {
            insertAfter(row).querySelector('input').focus();
        }
    });

    rows.addEventListener('paste', function (event) {
        var text = (event.clipboardData || window.clipboardData).getData('text');
        if (!/[\r\n]/.test(text) || event.target.tagName !== 'INPUT') { return; }
        event.preventDefault();
        var lines = text.split(/\r?\n/).map(function (s) { return s.trim(); }).filter(Boolean);
        var row = event.target.closest('.row');
        var input = row.querySelector('input');
        if (input.value.trim() === '' && lines.length) { input.value = lines.shift(); setInitial(row); }
        lines.forEach(function (line) {
            var next = row.nextElementSibling;
            if (next && next.querySelector('input').value.trim() === '') {
                row = next;
                row.querySelector('input').value = line;
                setInitial(row);
            } else if (count() < max) {
                row = insertAfter(row, line);
            }
        });
        row.querySelector('input').focus();
    });
})();
JS;


// --- Routing ----------------------------------------------------------------

list($lang, $langExplicit) = detect_language();

// Wherever this directory is mounted; with the .htaccess rewrite, SCRIPT_NAME
// is always this file.
define('BASE', rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/'));

$path = (string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);

// The directory itself without its slash. Apache usually adds the slash before
// this runs; PHP's built-in server and some hosts do not. A redirect would turn
// a POST into a GET and drop the form, so only GET and HEAD are redirected.
if ($path === BASE && $_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    $path = BASE . '/';
}
if ($path === BASE) {
    $query = isset($_SERVER['QUERY_STRING']) ? (string) $_SERVER['QUERY_STRING'] : '';
    header('Location: ' . BASE . '/' . ($query === '' ? '' : '?' . $query), true, 301);
    exit;
}
if (strpos($path, BASE . '/') !== 0) {
    message_page(404, t('notfound_title'), t('notfound_text'));
}
$route = rtrim((string) substr($path, strlen(BASE) + 1), '/');

if ($route === '' || $route === 'index.php') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        handle_form();
    }
    create_page();
}
if (preg_match('#^[^/]+(/[^/]+)?$#', $route)) {
    handle_link($route);
}
message_page(404, t('notfound_title'), t('notfound_text'));
