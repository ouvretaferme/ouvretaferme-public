<?php
namespace design;

/**
 * Test-sentinelle : une util-table-stack dont l'en-tête trie garde ses tris au téléphone. Sous 768 px, l'en-tête d'une
 * `util-table-stack` part avec les colonnes qu'il nomme ; `util-table-stack-sort` le garde, en rangée de liens de tri
 * derrière son `data-label` (« Trier par »), et n'y laisse que les cellules qui trient. Une cellule d'en-tête qui ne
 * trie pas s'y lirait comme un lien mort : elle se cache en cartes, par `util-table-stack-table-only` ou
 * `hide-sm-down` (la bande sous 768 px, celle de la pile).
 *
 * La règle vient d'un relevé du 27/11 sur la rangée de tri de `sort-voile-tete`, qu'une sentinelle tient depuis le
 * 2026-12-16. Le skill `ui` la porte sous « Une liste qu'on parcourt au téléphone ».
 *
 * Une liste en `util-table-stack-headed` garde sa tête au téléphone, et les liens de tri qu'elle montre avec elle : les
 * trois premiers relevés ne la visent pas. Une colonne qu'elle cache y perd le sien, le quatrième la relève. La
 * relecture du 2026-12-23 l'a vu sur la liste des paiements, où deux tris sur trois avaient disparu.
 *
 * Quatre relevés, chacun par `chemin:fonction`, le dernier par `chemin:fonction:tri` :
 * - `sortClass` : un en-tête `util-table-head` qui trie, dans un fichier qui n'écrit nulle part
 *   `util-table-stack-sort`. Il trie quand l'instruction qui l'ouvre dit « Trier par », ou quand ses cellules posent
 *   un lien de tri (`linkSort`, `getSortLink`, `$sort(`) dans un fichier qui écrit une `util-table-stack` ;
 * - `sortCell` : dans cet en-tête, et dans les fonctions du même fichier dont le nom finit par « head » et qui
 *   appellent `linkSort` (celles qui rendent les cellules d'un en-tête par un `match`), une cellule `<div` fille de
 *   l'en-tête qui n'appelle ni un lien de tri ni ne pose un lien, et qui ne se cache pas en cartes ;
 * - `sortTable` : une fonction qui écrit un `<thead` dont une cellule trie, sous une `<table class="… util-table-stack
 *   …">` : la sienne quand elle écrit sa table, sinon celle d'une fonction que la même fonction appelante rend avec
 *   elle (`getListTable()` et `getListTableHead()`). `util-table-stack-sort` ne vise que l'en-tête en div
 *   (`.util-table-stack-sort > .util-table-head`) : le tri d'un `thead` disparaît au téléphone ;
 * - `sortHidden` : dans une liste en `util-table-stack-headed`, `thead` ou en-tête en div, un tri dont la cellule se
 *   cache en cartes, sans que le même tri soit posé dans une cellule que le téléphone montre.
 *
 * La clé `chemin:fonction` garde la dernière ligne relevée de sa fonction : une fonction à deux cellules muettes ne
 * s'y compte qu'une fois, comme dans `ListCardsSentinel`.
 *
 * Ce qu'elle ne voit pas, et qui reste à la relecture :
 * - une classe ou un en-tête assemblés dans une autre instruction ou passés par un argument (`getStack()`), une
 *   classe `util-table-stack` posée par un ternaire dans une chaîne qui ne la nomme pas seule, et un en-tête dont ni
 *   l'ouverture ni les cellules ne posent de lien de tri ;
 * - la jonction entre la classe et l'en-tête : `sortClass` lit le fichier, pas la liste qui porte l'en-tête ;
 * - une cellule dont le tri vit dans une fonction appelée hors des fonctions nommées « head », que la sentinelle
 *   compte muette, et deux cellules écrites dans une même chaîne (`'</div><div>'`), qu'elle compte pour une ;
 * - les cellules d'un en-tête que sa propre instruction referme : seul `sortClass` le relève ;
 * - un tri que cache un élément posé dans une cellule visible, et l'en-tête en div d'une liste en
 *   `util-table-stack-headed` qu'une autre fonction ouvre, jugé comme sans cette classe.
 *
 * Lancement : dev/test package=design file=TableSortSentinel
 */
class TableSortSentinelTest extends \dev\SentinelTest {

	// Les appels qui posent un lien de tri : `Search::linkSort()` et le lien de `Nursery`.
	const SORT_CALLS = ['linkSort', 'getSortLink'];

	const RULE_CLASS = 'sortClass';
	const RULE_CELL = 'sortCell';
	const RULE_TABLE = 'sortTable';
	const RULE_HIDDEN = 'sortHidden';

	const DECLARED_CLASS = [];

	const DECLARED_CELL = [];

	const DEBT = 'dette relevée le 2026-12-16 sur origin/main : le tri au téléphone de cette liste util-table-stack serait une modification au téléphone, et les lots 360 sont arrêtés depuis le 2026-12-16 (un thead que util-table-stack-sort ne vise pas)';

	const SEARCHED = 'au téléphone, ni la tête ni son tri ne se montrent (décidé le 2026-12-26) : la liste arrive rangée du contact le plus récent au plus ancien, et la recherche par adresse la réduit';

	const LONGEST = 'au téléphone, ni la tête ni son tri ne se montrent (décidé le 2026-12-25) : la liste arrive rangée du temps le plus long au plus court, comme les trois autres onglets du temps de travail, dont ce relevé ne lit pas la table';

	const COMPARED = 'au téléphone, la tête nomme l\'année et celle d\'avant (décidé le 2026-12-26) : la liste arrive rangée de la plus forte vente à la plus faible, et le nom, le volume et le prix se trient au bureau';

	const COMPARED_AREA = 'au téléphone, la tête nomme la saison et celle d\'avant (décidé le 2026-12-26) : la liste arrive rangée de la plus grande surface à la plus petite, et le nom et la surface se trient au bureau';

	const COMPARED_HEAD = 'la tête du téléphone (`getCompareHead()`) porte les tris du bureau, le nom et le stock, que `PhoneProduct` éprouve';

	const BY_DATE = 'au téléphone, ni la tête ni son tri ne se montrent (décidé le 2026-12-28) : `getAllForVatJournal()` range toujours le journal de TVA par date, et ces liens n\'y changent rien au bureau non plus';

	const DECLARED_TABLE = [
		'accounting/journal/ui/Vat.u.php:getTableContainer' => self::BY_DATE,
		'accounting/proof/ui/Proof.u.php:getListTableHead' => self::DEBT,
		'base/mail/ui/Contact.u.php:getList' => self::SEARCHED,
		'base/product/ui/Product.u.php:getList' => self::COMPARED_HEAD,
		'commercialisation/selling/ui/Analyze.u.php:getBestCategoriesTable' => self::COMPARED,
		'commercialisation/selling/ui/Analyze.u.php:getBestCustomersTable' => self::COMPARED,
		'commercialisation/selling/ui/Analyze.u.php:getBestPlantsTable' => self::COMPARED,
		'commercialisation/selling/ui/Analyze.u.php:getBestProductsTable' => self::COMPARED,
		'commercialisation/selling/ui/Customer.u.php:getList' => self::DEBT,
		'crop/plant/ui/Analyze.u.php:getBestFamiliesTable' => self::COMPARED_AREA,
		'crop/plant/ui/Analyze.u.php:getBestPlantsTable' => self::COMPARED_AREA,
		'crop/plant/ui/Forecast.u.php:getList' => self::DEBT,
		'crop/plant/ui/ForecastSold.u.php:getList' => self::DEBT,
		'crop/series/ui/Analyze.u.php:getSeriesTable' => self::LONGEST,
		'crop/series/ui/Nursery.u.php:getList' => self::DEBT,
	];

	const FOLDED = 'la carte repliée ne montre que le nom et la dernière écriture : la liste serait rangée par une valeur que seul un rang déplié donne';

	const NAMED = 'au téléphone, l\'en-tête nomme les deux bords du rang en texte simple (décidé le 2026-12-25) : la liste arrive rangée par le nom, et la recherche par nom la réduit';

	const DECLARED_HIDDEN = [
		'accounting/thirdParty/ui/ThirdParty.u.php:list:id' => self::NAMED,
		'accounting/thirdParty/ui/ThirdParty.u.php:list:legalName' => self::NAMED,
		'accounting/thirdParty/ui/ThirdParty.u.php:list:name' => self::NAMED,
		'commercialisation/payment/ui/Admin.u.php:displayPayments:m1_id' => 'le numéro range comme la date de création, triable au téléphone : 60 paiements sur 421 338 sont hors de cet ordre en dev le 2026-12-23',
		// Le téléphone ne montre ni le dernier crédit ni le dernier débit, qui se lisent dans l'historique que la ligne ouvre
		'commercialisation/payment/ui/Wallet.u.php:getList:walletLastCreditAt' => 'la date du dernier crédit n\'est pas dans la carte (maquette validée le 2026-12-27)',
		'commercialisation/payment/ui/Wallet.u.php:getList:walletLastDebitAt' => 'la date du dernier débit n\'est pas dans la carte (maquette validée le 2026-12-27)',
		'main/admin/ui/AccountingStructure.u.php:display:cashflowAt' => self::FOLDED,
		'main/admin/ui/AccountingStructure.u.php:display:cashflows' => self::FOLDED,
		'main/admin/ui/AccountingStructure.u.php:display:createdAt' => self::FOLDED,
		'main/admin/ui/AccountingStructure.u.php:display:enableBankingAt' => self::FOLDED,
		'main/admin/ui/AccountingStructure.u.php:display:financialYearAt' => self::FOLDED,
		'main/admin/ui/AccountingStructure.u.php:display:operationFirstAt' => self::FOLDED,
		'main/admin/ui/AccountingStructure.u.php:display:operations' => self::FOLDED,
		'main/admin/ui/AccountingStructure.u.php:display:registerAt' => self::FOLDED,
		'main/admin/ui/AccountingStructure.u.php:display:startedAt' => self::FOLDED,
	];

	public function init() {

		foreach($this->getPhpTokens(['Trier par', 'util-table-stack', 'linkSort']) as $file => $tokens) {

			if(str_ends_with($file, '.t.php')) {
				continue;
			}

			foreach(self::findHeads($tokens) as [$function, $line, $hasSortClass, $cells]) {

				if($hasSortClass === FALSE) {
					$this->addFoundKey(self::RULE_CLASS, $file, $function, $line);
				}

				foreach($cells as [$cellFunction, $cellLine]) {
					$this->addFoundKey(self::RULE_CELL, $file, $cellFunction, $cellLine);
				}

			}

			foreach(self::findSortingTables($tokens) as [$function, $line]) {
				$this->addFoundKey(self::RULE_TABLE, $file, $function, $line);
			}

			foreach(self::findHiddenSorts($tokens) as [$function, $line, $sort]) {
				$this->addFoundKey(self::RULE_HIDDEN, $file, $function.':'.$sort, $line);
			}

		}

	}

	/**
	 * Le jeton à `$position` appelle-t-il un lien de tri : `linkSort`, `getSortLink` ou la closure `$sort(` ?
	 */
	private static function isSortCall(array $tokens, int $position): bool {

		$token = $tokens[$position];

		return (
			($token[0] === T_STRING and in_array($token[1], self::SORT_CALLS, TRUE)) or
			($token[0] === T_VARIABLE and $token[1] === '$sort' and ($tokens[$position + 1][0] ?? NULL) === '(')
		);

	}

	private static function isString(array $token): bool {
		return in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], TRUE);
	}

	private static function getFunctionAt(array $tokens, array $functions, int $position): string {

		$name = '{fichier}';

		foreach($functions as [$start, $end]) {
			if($position > $start and $position < $end) {
				$name = self::getFunctionName($tokens, $start);
			}
		}

		return $name;

	}

	private static function isStack(array $token): bool {
		return (self::isString($token) and preg_match('/(?<![\w-])util-table-stack(?![\w-])/', $token[1]) === 1);
	}

	private static function hasStack(array $tokens): bool {
		return array_any($tokens, fn($token) => self::isStack($token));
	}

	/**
	 * La liste ouverte avant `$position` dans la même fonction garde-t-elle sa tête au téléphone ? NULL quand la fonction
	 * n'en ouvre aucune.
	 */
	private static function isHeaded(array $tokens, array $functions, int $position): ?bool {

		$from = 0;

		foreach($functions as [$start, $end]) {
			if($position > $start and $position < $end) {
				$from = $start;
			}
		}

		for($previous = $position; $previous >= $from; $previous--) {
			if(self::isStack($tokens[$previous])) {
				return (preg_match('/(?<![\w-])util-table-stack-headed(?![\w-])/', $tokens[$previous][1]) === 1);
			}
		}

		return NULL;

	}

	/**
	 * Les cellules de l'en-tête qui s'ouvre avant `$after` posent-elles un lien de tri ? La région s'arrête quand les
	 * `<div` se referment.
	 */
	private static function regionSorts(array $tokens, int $after, int $balance): bool {

		for($position = $after; $position < count($tokens); $position++) {

			$token = $tokens[$position];

			if(self::isSortCall($tokens, $position)) {
				return TRUE;
			}

			if(self::isString($token)) {

				$balance += preg_match_all('/<div(?![\w-])/', $token[1]) - substr_count($token[1], '</div>');

				if($balance <= 0) {
					return FALSE;
				}

			}

		}

		return FALSE;

	}

	private static function hasSortClass(array $tokens): bool {

		foreach($tokens as $token) {
			if(self::isString($token) and preg_match('/(?<![\w-])util-table-stack-sort(?![\w-])/', $token[1]) === 1) {
				return TRUE;
			}
		}

		return FALSE;

	}

	/**
	 * Les en-têtes qui trient : pour chacun, la fonction, la ligne, si le fichier écrit `util-table-stack-sort`, et ses
	 * cellules muettes (fonction et ligne).
	 *
	 * @return array<array{string, int, bool, array}>
	 */
	private static function findHeads(array $tokens): array {

		$functions = self::getFunctions($tokens);
		$hasSortClass = self::hasSortClass($tokens);
		$hasStack = self::hasStack($tokens);
		$found = [];
		$headFunctions = [];

		foreach($tokens as $position => $token) {

			if(self::isString($token) === FALSE or preg_match('/util-table-head(?![\w-])/', $token[1]) !== 1) {
				continue;
			}

			if(self::isHeaded($tokens, $functions, $position)) {
				continue;
			}

			// L'instruction qui ouvre l'en-tête dit « Trier par » : seul cet en-tête est une rangée de tris.
			$end = $position;
			$sorts = FALSE;
			$open = 0;

			for($next = $position; $next < count($tokens) and $tokens[$next][0] !== ';'; $next++) {
				$end = $next;
				if(self::isString($tokens[$next])) {
					$open += preg_match_all('/<div(?![\w-])/', $tokens[$next][1]) - substr_count($tokens[$next][1], '</div>');
					$sorts = ($sorts or str_contains($tokens[$next][1], 'Trier par'));
				}
			}

			// Un en-tête que la même instruction referme n'a pas de cellules à lire.
			if($open <= 0) {

				for($next = $position; $next <= $end and $sorts === FALSE and $hasStack; $next++) {
					$sorts = self::isSortCall($tokens, $next);
				}

				if($sorts) {
					$found[] = [self::getFunctionAt($tokens, $functions, $position), $token[2], $hasSortClass, []];
				}

				continue;

			}

			// Ou ses cellules posent des liens de tri, dans un fichier qui écrit une util-table-stack : une liste en div
			// qui trie sans le dire à la rangée de tris.
			if($sorts === FALSE and $hasStack and self::regionSorts($tokens, $end + 1, $open)) {
				$sorts = TRUE;
			}

			if($sorts === FALSE) {
				continue;
			}

			$function = self::getFunctionAt($tokens, $functions, $position);
			$headFunctions[$function] = TRUE;
			$cells = self::getMuteCells($tokens, $functions, $position, $end + 1, TRUE);

			$found[] = [$function, $token[2], $hasSortClass, $cells];

		}

		if($found === []) {
			return [];
		}

		// Les fonctions qui rendent les cellules d'un en-tête (`getTableHead()`), hors de celle qui l'ouvre.
		foreach($functions as [$start, $end]) {

			$name = self::getFunctionName($tokens, $start);

			if(isset($headFunctions[$name]) or preg_match('/head$/i', $name) !== 1) {
				continue;
			}

			$sorts = FALSE;

			for($position = $start; $position < $end; $position++) {
				if(self::isSortCall($tokens, $position)) {
					$sorts = TRUE;
					break;
				}
			}

			if($sorts === FALSE) {
				continue;
			}

			$cells = self::getMuteCells($tokens, $functions, $start, $start + 1, FALSE, $end);

			if($cells !== []) {
				$found[] = [$name, $tokens[$start][2], TRUE, $cells];
			}

		}

		return $found;

	}

	/**
	 * Les cellules `<div` filles de l'en-tête que la rangée de tris ne sait pas lire : ni triées, ni cachées en cartes.
	 * Dans l'en-tête ouvert par l'instruction (`$bounded`), la région s'arrête quand les `<div` se referment ; dans une
	 * fonction de cellules, elle court jusqu'à la fin du corps.
	 *
	 * @return array<array{string, int}>
	 */
	private static function getMuteCells(array $tokens, array $functions, int $from, int $after, bool $bounded, ?int $until = NULL): array {

		$until ??= count($tokens);
		// L'instruction d'ouverture a déjà ouvert l'en-tête : ses propres `<div` ne sont pas des cellules.
		$balance = 1;
		$cells = [];
		$cell = NULL;

		for($position = $after; $position < $until; $position++) {

			$token = $tokens[$position];

			if(self::isString($token) === FALSE) {
				if($cell !== NULL and $token[0] !== T_WHITESPACE) {
					$cell['text'] .= ' '.$token[1];
				}
				continue;
			}

			$opens = preg_match_all('/<div(?![\w-])/', $token[1]);
			$closes = substr_count($token[1], '</div>');

			if($opens > 0 and $balance === 1) {
				$cells[] = $cell;
				$cell = ['text' => '', 'line' => $token[2], 'position' => $position];
			}

			if($cell !== NULL) {
				$cell['text'] .= ' '.$token[1];
			}

			$balance += $opens - $closes;

			if($bounded and $balance <= 0) {
				break;
			}

			if($balance < 1) {
				$balance = 1;
			}

		}

		$cells[] = $cell;
		$found = [];

		foreach($cells as $cell) {

			if($cell === NULL) {
				continue;
			}

			$sorts = preg_match('/linkSort|getSortLink|\$sort\s*\(|<a\s/', $cell['text']) === 1;
			$hidden = preg_match('/util-table-stack-table-only|hide-sm-down/', $cell['text']) === 1;

			if($sorts === FALSE and $hidden === FALSE) {
				$found[] = [self::getFunctionAt($tokens, $functions, $cell['position']), $cell['line']];
			}

		}

		return $found;

	}

	/**
	 * Les fonctions qui écrivent un `<thead` dont une cellule trie, quand la table qui le porte est une util-table-stack :
	 * la fonction écrit elle-même la `<table class="… util-table-stack …">`, ou une autre fonction du fichier l'écrit
	 * et la même fonction appelante les rend toutes deux (`getListTable()` et `getListTableHead()`). Une table qui porte
	 * `util-table-stack-headed` garde sa tête au téléphone : `findHiddenSorts()` la juge.
	 *
	 * @return array<array{string, int}>
	 */
	private static function findSortingTables(array $tokens): array {

		$heads = [];
		$tables = [];
		$own = [];
		$calls = [];

		foreach(self::getFunctions($tokens) as [$start, $end]) {

			$name = self::getFunctionName($tokens, $start);
			$thead = NULL;
			$sorts = FALSE;

			for($position = $start; $position < $end; $position++) {

				$token = $tokens[$position];

				if(self::isString($token) and str_contains($token[1], '<thead')) {
					$thead ??= $token[2];
				}

				if(self::isString($token) and str_contains($token[1], '<table')) {
					$own[$name] = TRUE;
				}

				if(self::isString($token) and str_contains($token[1], '<table') and preg_match('/(?<![\w-])util-table-stack(?![\w-])/', $token[1]) === 1 and preg_match('/(?<![\w-])util-table-stack-headed(?![\w-])/', $token[1]) === 0) {
					$tables[$name] = TRUE;
				}

				if(self::isSortCall($tokens, $position)) {
					$sorts = TRUE;
				}

				if($token[0] === T_STRING and ($tokens[$position + 1][0] ?? NULL) === '(' and in_array(($tokens[$position - 1][0] ?? NULL), [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], TRUE)) {
					$calls[$name][$token[1]] = TRUE;
				}

			}

			if($thead !== NULL and $sorts) {
				$heads[$name] = $thead;
			}

		}

		$found = [];

		foreach($heads as $head => $line) {

			// Une fonction qui écrit sa table la juge seule, sans chercher celle d'une fonction voisine.
			if(isset($own[$head])) {

				if(isset($tables[$head])) {
					$found[] = [$head, $line];
				}

				continue;

			}

			foreach($calls as $caller => $called) {

				if(isset($called[$head]) and array_intersect_key($called, $tables) !== []) {
					$found[] = [$head, $line];
					break;
				}

			}

		}

		return $found;

	}

	/**
	 * Les tris qu'une liste en `util-table-stack-headed` perd au téléphone : leur cellule s'y cache, et aucune cellule
	 * visible de la même tête ne pose le même tri.
	 *
	 * @return array<array{string, int, string}> La fonction, la ligne de la tête et le tri
	 */
	private static function findHiddenSorts(array $tokens): array {

		$functions = self::getFunctions($tokens);
		$headed = [];
		$calls = [];

		foreach($functions as [$start, $end]) {

			$name = self::getFunctionName($tokens, $start);

			for($position = $start; $position < $end; $position++) {

				if(self::isStack($tokens[$position]) and self::isHeaded($tokens, $functions, $position)) {
					$headed[$name] = TRUE;
				}

				if($tokens[$position][0] === T_STRING) {
					$calls[$name][$tokens[$position][1]] = TRUE;
				}

			}

		}

		$found = [];

		foreach($tokens as $position => $token) {

			if(self::isString($token) === FALSE) {
				continue;
			}

			$isTable = str_contains($token[1], '<thead');

			if($isTable === FALSE and preg_match('/util-table-head(?![\w-])/', $token[1]) !== 1) {
				continue;
			}

			$function = self::getFunctionAt($tokens, $functions, $position);

			// Une fonction qui n'écrit que la tête suit la table que la même fonction appelante rend avec elle.
			$isHeaded = self::isHeaded($tokens, $functions, $position) ?? array_any($calls, fn($called) => isset($called[$function]) and array_intersect_key($called, $headed) !== []);

			if($isHeaded === FALSE) {
				continue;
			}

			$hidden = [];
			$visible = [];

			foreach(self::getHeadCells($tokens, $position, $isTable) as $cell) {

				preg_match_all('/(?:'.implode('|', self::SORT_CALLS).'|\$sort)\s*\(\s*([^,)]+)/', $cell, $matches);

				$sorts = array_map(fn($sort) => trim($sort, '\'" '), $matches[1]);

				if(preg_match('/^[^>]*(?:util-table-stack-table-only|hide-sm-down)/', $cell) === 1) {
					array_push($hidden, ...$sorts);
				} else {
					array_push($visible, ...$sorts);
				}

			}

			foreach(array_diff($hidden, $visible) as $sort) {
				$found[] = [$function, $token[2], $sort];
			}

		}

		return $found;

	}

	/**
	 * Le source de chaque cellule de la tête ouverte à `$position` : les `<th` jusqu'au `</thead>`, ou les `<div` filles
	 * de l'en-tête jusqu'à ce qu'il se referme.
	 *
	 * @return array<string>
	 */
	private static function getHeadCells(array $tokens, int $position, bool $isTable): array {

		$tag = $isTable ? 'th' : 'div';
		$depth = 0;
		$cells = [];

		for($next = $position; $next < count($tokens); $next++) {

			if(self::isString($tokens[$next]) === FALSE) {
				if($cells !== []) {
					$cells[array_key_last($cells)] .= $tokens[$next][1];
				}
				continue;
			}

			foreach(preg_split('/(?=<\/?(?:'.$tag.'|thead)(?![\w-]))/', $tokens[$next][1]) as $piece) {

				if(str_starts_with($piece, '</thead')) {
					return $cells;
				}

				if(preg_match('/^<'.$tag.'(?![\w-])/', $piece) === 1) {

					// L'en-tête en div est lui-même une balise : ses cellules sont un niveau plus bas que celles d'un thead.
					if($depth === ($isTable ? 0 : 1)) {
						$cells[] = '';
					}

					$depth++;

				}

				if($cells !== []) {
					$cells[array_key_last($cells)] .= $piece;
				}

				if(str_starts_with($piece, '</'.$tag)) {

					$depth--;

					if($depth === 0 and $isTable === FALSE) {
						return $cells;
					}

				}

			}

		}

		return $cells;

	}

	public function testDetector(): void {

		$tokens = \dev\SentinelLib::getTokens(<<<'PHP'
			<?php
			class A {
				public function getList() {
					$h = '<div class="util-table util-table-stack util-table-stack-sort">';
					$h .= '<div class="util-table-head" data-label="'.s("Trier par").'">';
						$h .= '<div>'.$search->linkSort('name', 'Nom').'</div>';
						$h .= '<div class="util-table-stack-table-only"></div>';
						$h .= '<div class="hide-sm-down">Niveau</div>';
						$h .= '<div class="text-end">Gestes</div>';
						$h .= '<div>';
							$h .= $search->linkSort('date', 'Date');
						$h .= '</div>';
					$h .= '</div>';
					$h .= '<div class="util-table-row"><div>Ligne</div></div>';
				}
				public function getPlain() {
					$h = '<div class="util-table-head"><div>Nom</div></div>';
				}
				public function getHead() {
					return match($column) {
						'a' => '<div>'.$search->linkSort('a', 'A').'</div>',
						'b' => '<div>'.s("Projets").'</div>',
						'c' => '<div class="hide-sm-down">'.s("Niveau").'</div>',
					};
				}
				public function getTable() {
					$h = '<table class="tr-even util-table-stack util-list-cards">';
					$h .= '<thead><tr><th>'.$search->linkSort('name', 'Nom').'</th></tr></thead>';
				}
				public function getHeaded() {
					$h = '<table class="tr-even util-table-stack util-table-stack-headed util-list-cards">';
					$h .= '<thead><tr><th>'.$search->linkSort('name', 'Nom').'</th></tr></thead>';
				}
				public function getBare() {
					$h = '<div class="util-table util-table-stack">';
					$h .= '<div class="util-table-head">';
						$h .= '<div>'.$search->linkSort('name', 'Nom').'</div>';
					$h .= '</div>';
				}
				public function getClosed() {
					$h = '<div class="util-table-head" data-label="'.s("Trier par").'"><div>Nom</div></div>';
					$h = '<div class="util-table-head"><div>'.$search->linkSort('name', 'Nom').'</div></div>';
					$h = '<div class="util-table-head"><div>Nom</div></div>';
				}
				public function getOwn() {
					$h = '<table class="tr-even">';
					$h .= '<thead><tr><th>'.$search->linkSort('name', 'Nom').'</th></tr></thead>';
				}
				public function getHeadedTable() {
					$h = '<table class="util-table-stack util-table-stack-headed util-list-cards">';
					$h .= '<thead><tr>';
						$h .= '<th class="util-table-stack-table-only">'.$search->linkSort('id', '#', SORT_DESC).'</th>';
						$h .= '<th>'.$search->linkSort('name', 'Nom').'<span class="util-table-stack-card-only">'.$search->linkSort('date', 'Date').'</span></th>';
						$h .= '<th class="util-table-stack-table-only">'.$search->linkSort('date', 'Date').'</th>';
						$h .= '<th class="hide-sm-down">'.$sort('town', 'Commune').'</th>';
					$h .= '</tr></thead>';
					$h .= '<tr><th class="util-table-stack-table-only">'.$search->linkSort('body', 'Corps').'</th></tr>';
				}
				public function getHeadedList() {
					$h = '<div class="util-table util-table-stack util-table-stack-headed">';
					$h .= '<div class="util-table-head">';
						$h .= '<div class="util-table-stack-table-only">'.$search->linkSort('id', '#').'</div>';
						$h .= '<div>';
							$h .= '<div>'.s("Montant").'</div>';
							$h .= '<div class="util-table-stack-card-only">'.$search->linkSort('date', 'Date').'</div>';
						$h .= '</div>';
						$h .= '<div>'.s("Statut").'</div>';
						$h .= '<div class="util-table-stack-table-only">'.$search->linkSort('date', 'Date').'</div>';
					$h .= '</div>';
					$h .= '<div class="util-table-stack-table-only">'.$search->linkSort('body', 'Corps').'</div>';
				}
				public function getHeadedCaller() {
					return $this->getHeadedOpen().$this->getHeadedCells();
				}
				public function getHeadedOpen() {
					return '<table class="util-table-stack util-table-stack-headed">';
				}
				public function getHeadedCells() {
					return '<thead><tr><th class="util-table-stack-table-only">'.$search->linkSort('id', '#').'</th></tr></thead>';
				}
				public function getSameSort() {
					$h = '<table class="util-table-stack util-list-cards">';
					$h .= '<thead><tr><th class="util-table-stack-table-only">'.$search->linkSort('id', '#').'</th></tr></thead>';
				}
			}
			PHP);

		$this->assertEquals(FALSE, self::hasSortClass(\dev\SentinelLib::getTokens('<?php $h = \'<div class="util-table-stack util-table-stack-line">\';')));
		$this->assertEquals(TRUE, self::hasSortClass($tokens));

		$heads = self::findHeads($tokens);

		$this->assertEquals([['getList', 5, TRUE, [['getList', 9]]], ['getBare', 36, TRUE, []], ['getClosed', 41, TRUE, []], ['getClosed', 42, TRUE, []], ['getHead', 19, TRUE, [['getHead', 22]]]], array_map(fn($head) => array_slice($head, 0, 4), $heads));
		$this->assertEquals([['getTable', 28], ['getSameSort', 83]], self::findSortingTables($tokens));

		$this->assertEquals([['getHeadedTable', 51, 'id'], ['getHeadedTable', 51, 'town'], ['getHeadedList', 61, 'id'], ['getHeadedCells', 79, 'id']], self::findHiddenSorts($tokens));

	}

	public function testSortClass(): void {

		$this->assertDeclared(self::RULE_CLASS, self::DECLARED_CLASS, 'en-tête qui trie dans un fichier sans util-table-stack-sort (le code fait foi : poser util-table-stack-sort et le data-label « Trier par » sur la liste, qui garde l\'en-tête en rangée de liens de tri au téléphone)');

	}

	public function testSortCell(): void {

		$this->assertDeclared(self::RULE_CELL, self::DECLARED_CELL, 'cellule d\'un en-tête qui trie, ni triée ni cachée en cartes (le code fait foi : poser util-table-stack-table-only ou hide-sm-down sur la cellule qui ne trie pas, ou y poser son lien de tri)');

	}

	public function testSortTable(): void {

		$this->assertDeclared(self::RULE_TABLE, self::DECLARED_TABLE, 'thead qui trie dans une table util-table-stack, dont le tri disparaît au téléphone (le code fait foi : poser util-table-stack-headed sur la table, qui garde sa tête au téléphone, un en-tête en div util-table-head qui porte util-table-stack-sort, ou déclarer dans DECLARED_TABLE, avec sa raison, la liste qui garde son tri au bureau)');

	}

	public function testSortHidden(): void {

		$this->assertDeclared(self::RULE_HIDDEN, self::DECLARED_HIDDEN, 'tri dont la cellule se cache au téléphone, dans une liste util-table-stack-headed (le code fait foi : poser le même lien de tri dans une cellule que le téléphone montre, dans un util-table-stack-card-only à côté de la valeur qu\'il range, ou déclarer dans DECLARED_HIDDEN, avec sa raison, le tri que le téléphone n\'offre pas)');

	}

}
?>
