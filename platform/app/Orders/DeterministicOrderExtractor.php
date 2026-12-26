<?php
namespace App\Orders;
use App\Models\Merchant;
/**
 * Backend-side extraction from customer turns (Bangla / Banglish /
 * English). Deterministic and testable; the AI extractor only fills
 * gaps this misses (unlabelled name/address). Everything returned is
 * still validated by the backend (OrderCaptureService /
 * SalesConversationService) before anything is created or changed.
 * Order slots come from ALL customer turns (latest correction wins);
 * intent_type / modify fields come from the LATEST turn only, so an
 * old "order korbo" never masks a new "cancel koren".
 */
class DeterministicOrderExtractor {
 public static function banglaDigits(string $s): string {
  return strtr($s, ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4',
   '৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9']);
 }
 public static function normalizePhone(?string $raw): ?string {
  if (!$raw) return null;
  $d = preg_replace('/\D+/', '', self::banglaDigits($raw));
  if (str_starts_with($d, '880')) $d = substr($d, 3);
  if (preg_match('/^1[3-9]\d{8}$/', $d)) $d = '0'.$d;
  return preg_match('/^01[3-9]\d{8}$/', $d) ? $d : null;
 }
 public function extract(Merchant $merchant, array $history): array {
  $userTurns = array_values(array_filter($history,
   fn ($t) => ($t['role'] ?? '') === 'user'));
  $text = implode("\n", array_map(fn ($t) => (string) $t['body'], $userTurns));
  $ascii = self::banglaDigits($text);
  $intent = (bool) preg_match(
   '/order|অর্ডার|কিনতে|নিতে\s*চাই|নিব|কনফার্ম|confirm|kinbo|nite\s*chai|'
   .'order\s*korte|পাঠিয়ে\s*দিন|pathiye|deliver|ডেলিভারি/iu', $text);
  // Product: latest customer mention wins; longest name wins ties.
  $productId = null;
  $products = $merchant->products()->orderByRaw('LENGTH(name) DESC')->get();
  foreach (array_reverse($userTurns) as $turn) {
   foreach ($products as $p) {
    if (mb_stripos((string) $turn['body'], $p->name) !== false) {
     $productId = $p->id; break 2;
    }
   }
  }
  // Latest mention wins (customer correcting themselves), as with
  // labelled name/address below.
  $quantity = 1;
  if (preg_match_all('/(\d{1,3})\s*(?:ta|টি|টা|pcs?|pieces?|x\b)/iu', $ascii, $m)) {
   $quantity = max(1, min(100, (int) end($m[1])));
  } elseif (preg_match('/(?:quantity|qty|পরিমাণ|order|অর্ডার)\s*[:：]?\s*(\d{1,3})\b/iu', $ascii, $m)
   || preg_match('/\bx\s*(\d{1,3})\b/i', $ascii, $m)) {
   $quantity = max(1, min(100, (int) $m[1]));
  }
  $phone = null;
  if (preg_match_all('/(?:\+?880|0)?1[3-9][\d\s-]{7,}\d/', $ascii, $m)) {
   foreach (array_reverse($m[0]) as $candidate) {
    $phone = self::normalizePhone($candidate);
    if ($phone) break;
   }
  }
  $name = $this->labelled($text,
   '/(?:নাম|name|nam)(?:\s+(?:change|poriborton|bodle|update)'
   .'(?:\s+(?:koren|kore den|hobe))?)?\s*[:：]\s*([^\n,।]+)/iu');
  $address = $this->labelled($text,
   '/(?:ঠিকানা|address|thikana)(?:\s+(?:change|poriborton|bodle|update)'
   .'(?:\s+(?:koren|kore den|hobe))?)?\s*[:：]\s*([^\n]+)/iu');
  if ($address === null) {
   // Unlabelled address line: contains a location marker and is long
   // enough to be an address, not a greeting/question.
   foreach (preg_split('/\R/', $text) as $line) {
    $line = trim($line);
    if (mb_strlen($line) >= 12 && preg_match(
     '/road|house|block|sector|রোড|বাসা|ব্লক|সেক্টর|ঢাকা|dhaka|gazipur|গাজীপুর|'
     .'chattogram|চট্টগ্রাম|khulna|খুলনা|sylhet|সিলেট|rajshahi|রাজশাহী|barishal|বরিশাল|rangpur|রংপুর/iu',
     $line) && !preg_match('/নাম|name|nam\s*[:：]/iu', $line)) {
     $address = $line; break;
    }
   }
  }
  if ($name !== null) $name = trim(preg_replace('/\d[\d\s-]{6,}\d/', '', $name));
  if ($address !== null) {
   $address = trim(preg_replace('/(?:\+?880|0)?1[3-9][\d\s-]{7,}\d/', '', $address), " \t,");
  }
  // Giving product + name + phone + address is itself order intent.
  if ($productId && $name && $phone && $address) $intent = true;
  $latest = (string) (end($userTurns)['body'] ?? '');
  // Explicit order/confirm intent in the CURRENT turn only. History
  // intent/slots alone must never create an order (e.g. a discount
  // question after a cancellation resurrecting the cancelled order).
  $currentIntent = (bool) preg_match(
   '/order|অর্ডার|কিনতে|নিতে\s*চাই|নিব|কনফার্ম|confirm|kinbo|nite\s*chai|'
   .'order\s*korte|পাঠিয়ে\s*দিন|pathiye|deliver|ডেলিভারি/iu', $latest);
  return array_merge(
   ['intent' => $intent, 'current_order_intent' => $currentIntent,
    'product_id' => $productId,
    'quantity' => $quantity, 'customer_name' => $name ?: null,
    'phone' => $phone, 'address' => $address ?: null],
   $this->intentFields($latest, $intent, $currentIntent));
 }
 /**
  * Structured intent of the latest customer turn:
  * intent_type order|negotiate|cancel|modify|handoff|confirm|catalog|
   * greeting|question,
  * conditional_cancel ("free na dile cancel korbo"), negotiate_kind
  * free_delivery|discount + requested_discount, modify_* fields, and
  * response yes|no for answering a pending confirmation.
  */
 private function intentFields(string $latest, bool $orderIntent,
  bool $currentIntent = false): array {
  $s = self::banglaDigits($latest);
  $has = fn (string $re) => (bool) preg_match($re, $s);
  $handoff = $has('/human|real person|customer care|operator|agent er sathe|'
   .'manush|মানুষ|কাস্টমার কেয়ার|merchant er sathe|malik er sathe|'
   .'shop owner|dokandar|দোকানদার/iu');
  $cancel = $has('/cancel|বাতিল|batil/iu');
  $freeDelivery = $has('/free delivery|delivery free|ডেলিভারি ফ্রি|ফ্রি ডেলিভারি|'
   .'delivery charge (free|maf|maaf|waive|bad|kom)|charge maf|চার্জ মাফ|'
   .'delivery (charge )?(maf|maaf|waive)|courier charge (free|maf)/iu');
  $discount = $has('/discount|ছাড়|char den|dam kom|price kom|koman|komano|'
   .'কমিয়ে|কমান|less price|price reduce|offer den|কম রাখ/iu');
  $negotiate = $freeDelivery || $discount;
  $catalog = $has('/catalog|catalogue|price list|product list|ki ki (ache|product)|'
   .'সব (পণ্য|প্রোডাক্ট)|পণ্যের তালিকা|ক্যাটালগ|dam(er)? list|price gula|'
   .'products? (dekhan|dekhaw|show|list)|show (me )?(the )?(products?|catalog)|'
   .'gimme (the )?catalog|ki ki bikri/iu');
  // Browsing UI/search turns are catalog, never ordering, unless the
  // same turn explicitly says order/confirm.
  $browsing = $has('/best ?seller|popular|beshi bikri|জনপ্রিয়|সেরা পণ্য|'
   .'budget|under \d|search|khujchi|খুঁজছি|aro dekhan|more products|'
   .'\btype\b.*(kichu|ache|nai)|kichu (ache|nai)|onno (product|kichu)/iu');
  $messy = $has('/messy|bujhte parchi na|bujha jacche na|clear na|'
   .'porishkar na|পরিষ্কার না|বুঝতে পারছি না|guchiye|সাজিয়ে/iu');
  // Browsing phrases (live transcript 2026-12-25): these exit ORDERING
  // and must never slot-prompt, whatever history/pending state says.
  $repeatList = $has('/\b(list|talika|তালিকা)\b[^\n]*\b(abr|abar|again|deu|dao|den|dekhan|show)\b|'
   .'\b(abr|abar|again)\b[^\n]*\b(list|talika|তালিকা)\b|'
   .'\b(list|talika)\s+(deu|dao|den|dekhan)\b/iu');
  $confusion = $has('/ki (boltecho|bolcho|bolteso|bolchen)|কী বলছ|'
   .'bujhte parlam na|bujhi nai|mane ki|what do you mean/iu');
  $whatAvailable = $has('/^\s*ki\s+ache\b|ki pawa jay|what do you have|'
   .'কী আছে|কি আছে/iu');
  $suggest = $has('/suggest|recommend|poramorsho|পরামর্শ|konta (nibo|valo|bhalo)|'
   .'ki nibo/iu');
  $other = $has('/\b(na\s+)?(r|ar|আর)\s+kichu\s+(nai|ache)\b|'
   .'onno kichu|anything else|other (options?|products?)|আর কিছু/iu');
  $catalogAction = $confusion ? 'clarify'
   : ($repeatList ? 'repeat'
   : ($other ? 'other' : ($suggest ? 'suggest' : null)));
  $browsingPhrase = $repeatList || $confusion || $whatAvailable
   || $suggest || $other;
  // Ordinal product reference in the current turn ("Order for 4th",
  // "4 number ta", "char number"): resolved against the last shown
  // list snapshot by SalesConversationService, never from history.
  $ordinal = null;
  if (preg_match('/\b(\d{1,2})(?:st|nd|rd|th)\b/i', $s, $m)
   || preg_match('/\b(\d{1,2})\s*(?:number|no\.?|নম্বর)\b/iu', $s, $m)) {
   $ordinal = (int) $m[1];
  } elseif (preg_match('/\b(ek|dui|tin|char|panch|choy|shat|at|noy|dosh)'
   .'\s+number\b|\b(first|second|third|fourth|fifth|sixth|'
   .'seventh|eighth|ninth|tenth)\b/i', $s, $m)) {
   $words = ['first'=>1,'second'=>2,'third'=>3,'fourth'=>4,'fifth'=>5,
    'sixth'=>6,'seventh'=>7,'eighth'=>8,'ninth'=>9,'tenth'=>10,
    'ek'=>1,'dui'=>2,'tin'=>3,'char'=>4,'panch'=>5,'choy'=>6,'shat'=>7,
    'at'=>8,'noy'=>9,'dosh'=>10];
   $ordinal = $words[mb_strtolower($m[1] ?: $m[2])] ?? null;
  }
  // Bare ordinal: the WHOLE turn is just a list position ("4th", "4",
  // "the 4th", "fourth", "4 number ta"). SalesConversationService
  // resolves it against the last shown list (details + order/qty
  // ask) — it must never fall through to catalog search ("4th" ->
  // "No matches"). A bare number can also be a quantity answer; the
  // service guards that by mode/pending question, not here.
  $bareOrdinal = null;
  if (preg_match('/^\s*(?:the\s+)?(\d{1,2})(?:st|nd|rd|th)?'
    .'(?:\s*(?:number|no\.?|নম্বর))?(?:\s+ta)?\s*[.!]?\s*$/iu', $s, $m)) {
   $bareOrdinal = (int) $m[1];
  } elseif (preg_match('/^\s*(?:the\s+)?(first|second|third|fourth|'
    .'fifth|sixth|seventh|eighth|ninth|tenth)(?:\s+ta)?\s*[.!]?\s*$/i', $s, $m)) {
   $bareOrdinal = ['first'=>1,'second'=>2,'third'=>3,'fourth'=>4,
    'fifth'=>5,'sixth'=>6,'seventh'=>7,'eighth'=>8,'ninth'=>9,
    'tenth'=>10][mb_strtolower($m[1])];
  }
  if ($bareOrdinal !== null) $ordinal = $bareOrdinal;
  // "na dile / na hole / otherwise ... cancel" = conditional cancel: a
  // negotiation lever, never an immediate cancellation.
  $conditional = $cancel && $has('/na dile|na hole|nahole|na hoile|'
   .'otherwise|নাহলে|না দিলে|না হলে|dite na parle/iu');
  $modify = $this->modifyFields($s);
  $response = $this->response($s);
  // Pure greeting/smalltalk ("Hi", "kemon acho?") is browsing, never a
  // slot answer, whatever order history says. Combined with explicit
  // ordering ("Hi, X order korte chai") the ordering intent wins:
  // greetingKind only matches when nothing substantive remains, and
  // the match below also requires no current order intent.
  $greetingKind = $this->greetingKind($s);
  $type = match (true) {
   $browsingPhrase || $catalog || $messy
    || ($browsing && !$currentIntent) => 'catalog',
   $handoff => 'handoff',
   $negotiate && $conditional => 'negotiate',
   $cancel => 'cancel',
   $modify !== [] => 'modify',
   $negotiate => 'negotiate',
   $greetingKind !== null && !$currentIntent => 'greeting',
   $response !== null && mb_strlen(trim($s)) <= 30 => 'confirm',
   $orderIntent => 'order',
   default => 'question',
  };
  $requested = null;
  if ($discount && preg_match(
   '/(\d+(?:\.\d{1,2})?)\s*(?:taka|tk|টাকা)?\s*(?:discount|ছাড়|char)/iu', $s, $m)) {
   $requested = number_format((float) $m[1], 2, '.', '');
  } elseif ($discount && preg_match(
   '/(?:discount|ছাড়)\s*(?:of\s*)?(\d+(?:\.\d{1,2})?)/iu', $s, $m)) {
   $requested = number_format((float) $m[1], 2, '.', '');
  }
  return ['intent_type' => $type, 'conditional_cancel' => $conditional,
   'negotiate_kind' => $freeDelivery ? 'free_delivery'
    : ($discount ? 'discount' : null),
   'requested_discount' => $requested,
   'modify_address' => $modify['address'] ?? null,
   'modify_phone' => $modify['phone'] ?? null,
   'modify_quantity' => $modify['quantity'] ?? null,
   'modify_phone_invalid' => $modify['phone_invalid'] ?? false,
   'response' => $response, 'catalog_apology' => $messy && !$catalog,
   'catalog_action' => $catalogAction,
   'catalog_search' => $suggest || $whatAvailable,
   'ordinal_position' => $ordinal, 'bare_ordinal' => $bareOrdinal,
   'greeting_kind' => $greetingKind];
 }
 /**
  * Greeting/smalltalk kind when the WHOLE turn is smalltalk
  * (salam|how_are_you|thanks|bye|hello), else null. A greeting prefix
  * on a substantive turn ("Hi, dam koto?", "Hi, X order korbo")
  * returns null so the substantive intent decides.
  */
 private function greetingKind(string $s): ?string {
  $phrases = [
   'salam' => '/assalamu?\s*alaikum|as-?salamu?\s*ala[yi]kum|'
    .'wa\s*alaikum(?:\s*assalam)?|\bsalam\b|আসসালামু\s*আলাইকুম|সালাম/iu',
   'bye' => '/\bbye+\b|goodbye|allah\s*hafez|khuda\s*hafez|'
    .'আল্লাহ\s*হাফেজ|বিদায়/iu',
   'thanks' => '/thank\s*you|\bthanks\b|dhonnobad|shukriya|ধন্যবাদ/iu',
   'how_are_you' => '/kemon\s*(acho|achen|asos|achis)|ki\s*khobor|'
    .'how\s*are\s*you|কেমন\s*(আছেন|আছো|আছ)|কী\s*খবর|কি\s*খবর/iu',
   'hello' => '/\bhi+\b|\bhello+\b|\bhey\b|'
    .'good\s*(morning|afternoon|evening|night)|হ্যালো|'
    .'শুভ\s*(সকাল|দুপুর|বিকাল|বিকেল|সন্ধ্যা|রাত্রি|রাত)/iu',
  ];
  $kind = null; $rest = $s;
  foreach ($phrases as $k => $re) {
   if (preg_match($re, $rest)) $kind ??= $k;
   $rest = preg_replace($re, ' ', $rest);
  }
  if ($kind === null) return null;
  $rest = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($rest));
  $filler = ['vai','bhai','apu','sir','madam','please','plz','ji','ha',
   'hmm','ok','okay','ভাই','আপু','জি','হ্যাঁ'];
  $words = array_filter(explode(' ', trim($rest)),
   fn ($w) => $w !== '' && !in_array($w, $filler, true));
  return $words === [] ? $kind : null;
 }
 /** Explicit change requests only; a bare labelled value is a slot. */
 private function modifyFields(string $s): array {
  $change = (bool) preg_match('/change|poriborton|পরিবর্তন|bodle|বদলে|'
   .'update|notun|নতুন|new address|new number|thik kore|ঠিক করে/iu', $s);
  $out = [];
  if ($change) {
   $addr = $this->labelled($s,
    '/(?:ঠিকানা|address|thikana)\s*[:：]\s*([^\n]+)/iu');
   if ($addr === null && preg_match(
    '/(?:address|thikana|ঠিকানা)\s+(?:change|poriborton|bodle|update)'
    .'\s*(?:koren|kore den|hobe)?\s*[:：]?\s*([^\n]+)/iu', $s, $m)) {
    $addr = trim($m[1]);
   }
   if ($addr !== null && mb_strlen($addr) >= 10) $out['address'] = $addr;
   if (preg_match('/phone|number|mobile|নম্বর|নাম্বার/iu', $s)) {
    if (preg_match('/(?:\+?880|0)?1[3-9][\d\s-]{7,}\d/', $s, $m)
     && ($ph = self::normalizePhone($m[0]))) {
     $out['phone'] = $ph;
    } elseif (preg_match('/\d[\d\s-]{4,}\d/', $s)) {
     // Attempted phone change, but no valid BD number in it.
     $out['phone_invalid'] = true;
    }
   }
  }
  // Quantity change: "quantity 3 koren", "3 ta kore den", "poriman 2".
  if (preg_match('/(?:quantity|qty|poriman|পরিমাণ)\s*[:：]?\s*(\d{1,3})'
    .'\s*(?:ta|টি|টা)?\s*(?:koren|kore|hobe|lagbe|den)?/iu', $s, $m)
   && ($change || preg_match('/koren|kore den|hobe|lagbe/iu', $s))) {
   $out['quantity'] = max(1, min(100, (int) $m[1]));
  } elseif (preg_match('/(\d{1,3})\s*(?:ta|টি|টা)\s*(?:kore den|koren|lagbe ekhon|nibo ekhon)/iu', $s, $m)) {
   $out['quantity'] = max(1, min(100, (int) $m[1]));
  }
  return $out;
 }
 private function response(string $s): ?string {
  $t = mb_strtolower(trim($s, " \t\n.!।"));
  if (preg_match('/^(ha|hya|হ্যাঁ|yes|ji|জি|ok|okay|thik ache|ঠিক আছে|confirm|কনফার্ম|koren|করেন|kore den)(\b|\s|$)/iu', $t)) return 'yes';
  if (preg_match('/^(na|না|no|nope|keep|rakhen|রাখেন|thak|থাক|lagbe na|chai na)(\b|\s|$)/iu', $t)) return 'no';
  if (preg_match('/\bconfirm\b|কনফার্ম/iu', $t)) return 'yes';
  return null;
 }
 private function labelled(string $text, string $pattern): ?string {
  // Last labelled value wins (customer correcting themselves).
  if (preg_match_all($pattern, $text, $m)) {
   $v = trim(end($m[1]));
   return $v === '' ? null : $v;
  }
  return null;
 }
}
