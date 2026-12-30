<?php
namespace design;

/**
 * Test-sentinelle : une feuille de package ne place pas les cellules d'une liste du socle.
 *
 * Une règle compte quand elle place un rang ou une cellule d'une `util-table-stack`, à toutes les largeurs : par
 * `order`, par `display: contents`, par sa rangée (`grid-row`), par son aire (`grid-area`), aire nommée comprise, ou par
 * toute colonne qui n'est pas un nom seul (`grid-column: 2`, `span 2`, `1 / amounts`), `auto` compris. Les pistes
 * (`grid-template-columns`) comptent sur un rang, dont elles placent les cellules. Une entrée par sélecteur déplié, à la
 * ligne de sa première déclaration comptée.
 *
 * Le balisage se lit dans les `*.u.php` et les `*.v.php`. Les chaines d'une méthode se recousent dans l'ordre où elle
 * les écrit, un appel à une méthode de la même classe devient ce que celle-ci écrit, une variable qui ne porte que des
 * classes devient ces classes, et chaque balise se lit avec son parent :
 * - une liste est un `table`, une `util-table` ou une `util-table-stack` ;
 * - un rang est un `tr` ou un élément qui porte une classe de `ROWS`. Écrit loin de sa liste, il compte quand l'un de
 *   ses éléments porte une classe `util-table-stack-*` ;
 * - une cellule est un `td`, un `th` ou l'enfant direct d'un rang. Écrite loin de son rang, elle compte quand elle porte
 *   elle-même une classe `util-table-stack-*`, sauf un `span`, qui est un mot d'une cellule. Quand une feuille efface une
 *   cellule par `display: contents`, ses enfants prennent sa place dans le rang et comptent comme elle.
 * Une règle se rattache par la classe de son sujet, ou par sa place sous la liste, nommée par sa classe ou par
 * `util-table-stack` sous un conteneur de la page (`.x-list > .util-table-row > :first-child`).
 *
 * Restent dehors :
 * - les colonnes posées sur la liste elle-même, que `util-table` demande à l'usage ;
 * - une colonne nommée (`grid-column: amount`), qui rattache la cellule à une colonne que sa liste déclare : la page du
 *   design system l'enseigne pour ranger au bureau des cellules écrites dans l'ordre du téléphone. La lecture ne
 *   regarde pas la largeur : au téléphone non plus, elle ne compte pas ;
 * - la grille interne d'une cellule, qui range ce que la cellule contient ;
 * - les grilles qui ne sont pas une `util-table-stack` : un calendrier, un plan, une frise.
 *
 * La règle vient de la décision du 2026-12-26 sur le CSS propre aux écrans (skill `ui`, « Règles CSS ») : une cellule
 * placée par la feuille de son écran dit qu'une variante manque au socle. L'existant est gelé feuille par feuille dans
 * `DECLARED`, qui ne peut que baisser, pris sur `origin/main` à `8332ee26a7` le 2026-12-26 : 182 sélecteurs, de 167
 * règles, dans 36 feuilles. Une place qu'une seule liste emploie se déclare dans `OWN`, par son sélecteur déplié et avec
 * sa raison ; la même place dans une deuxième feuille entre au socle. Les feuilles d'impression et les gabarits qu'une
 * structure choisit sortent de la règle, par `PackageSubjectSentinelTest::EXEMPT`.
 *
 * Une liste qui prend `util-table-stack` fait entrer d'un coup les places que sa feuille portait déjà : c'est à ce
 * moment qu'elles vont au socle ou dans `OWN` (skill `migrer-mobile`).
 *
 * Une classe posée à la fois dans une `util-table-stack` et dans une autre grille compte partout où sa règle ne nomme
 * pas cette autre grille.
 *
 * Ce qu'elle ne voit pas, et qui reste à la relecture :
 * - une classe que le code compose (`'treatment-row-'.$name`), passe en argument, lit d'une constante ou ajoute à un
 *   tableau (`$classes[] = …`), et un balisage écrit en JavaScript ;
 * - un rang ou une cellule que rend une autre classe que celle de la liste, ou reçus en argument, quand aucun élément
 *   du rang ne porte une classe `util-table-stack-*` ;
 * - une règle qui ne nomme pas la liste : son identifiant seul (`#x > tbody > tr > td`), un conteneur de la page et le
 *   rang (`.x-page .util-table-row > :last-child`), ou une variante du socle (`.util-table-stack-compact`,
 *   `.util-list-cards`) ;
 * - une place échangée contre une autre dans la même feuille, à compte égal, et une propriété de plus dans une règle
 *   déjà comptée ;
 * - une place obtenue sans grille ni `order` : `position: absolute`, `margin-left: auto`, `flex-direction: row-reverse` ;
 * - une place posée en `style` dans le balisage ;
 * - une liste qui refait ses cartes à la main, `util-table` ou `table` sans `util-table-stack` (`journal-list`,
 *   `cash-flow-list`) ;
 * - la même place dans deux feuilles : la deuxième se voit en relisant `OWN`.
 *
 * Ce qu'elle peut lire de travers :
 * - un compte qui baisse sans qu'une règle soit partie vient d'un balisage que la lecture ne suit plus, une méthode
 *   passée dans une autre classe par exemple : la déclaration ne se baisse pas, le balisage se relit ;
 * - un élément écrit dans une variable avant son conteneur se lit comme l'enfant de ce qui est ouvert à ce moment : la
 *   corbeille `.toolbox-composition-calendar-remove`, écrite avant le bloc qui la porte, compte comme une cellule.
 *
 * Lancement : dev/test package=design file=StackPlacementSentinel
 */
class StackPlacementSentinelTest extends \dev\SentinelTest {

	const RULE = 'stackPlacement';

	const RULE_OWN = 'stackPlacementOwn';

	const COLUMNS = ['grid-column', 'grid-column-start', 'grid-column-end'];

	// `grid-area` écrit d'un coup la rangée et la colonne
	const PLACES = ['order', 'grid-area', 'grid-row', 'grid-row-start', 'grid-row-end', ...self::COLUMNS];

	// Les pistes d'un rang placent ses cellules ; celles d'une cellule rangent ce qu'elle contient
	const TRACKS = ['grid', 'grid-template', 'grid-template-areas', 'grid-template-columns'];

	// `amount`, et ni `2`, ni `span 2`, ni `1 / amounts`, ni `auto`, qui défait une place écrite plus haut
	const PATTERN_COLUMN_NAME = '/^(?!(?:auto|inherit|initial|revert|unset)$)[a-z_][\w-]*$/i';

	const ROWS = ['util-table-row', 'util-table-head', 'util-table-title'];

	const PATTERN_ROW = '/(?<![\w.#-])tr(?![\w-])|\.util-table-(?:row|head|title)(?![\w-])/';

	const PATTERN_CELL = '/(?<![\w.#-])(?:td|th)(?![\w-])/';

	const PATTERN_STACK_CLASS = '/^util-table-stack-/';

	const PATTERN_STACK = '/\.util-table-stack(?![\w-])/';

	const VOID = ['br', 'col', 'hr', 'img', 'input', 'wbr'];

	// Dans le balisage recousu, ce que le code calcule entre deux chaines, puis ce qui borne l'appel d'une méthode de la
	// même classe : son nom, remplacé par ce qu'elle écrit
	const UNKNOWN = "\x01";

	const CALL = "\x02";

	const CALL_END = "\x03";

	/**
	 * Les places qu'une seule liste emploie, `feuille:sélecteur déplié => raison`, à toutes les largeurs où ce sélecteur les
	 * pose.
	 */
	const OWN = [
		'accounting/preaccounting/static/css/preaccounting.css:table.sale-accounts > tbody > tr > .sale-accounts-group' => "le client fusionne au bureau la colonne de ses articles, et se lit au téléphone une fois, au-dessus du premier",
		'commercialisation/quotation/static/css/quotation.css:.quotation-table-reason' => "la raison d'un produit sans prix court de la deuxième colonne à la dernière d'une grille dont le nombre de colonnes change avec la région, la variation et « Mes réponses »",
		'commercialisation/quotation/static/css/quotation.css:table.quotation-table > :is(thead, tbody)' => "la seule util-table écrite en table : au bureau, ses rangs se posent sur les pistes de la grille, et thead et tbody s'effacent devant eux",
		'crop/series/static/css/compare.css:.compare-figures-farm > .compare-figures-yield' => "le titre d'une ferme porte deux valeurs au téléphone, sa surface au bout de son nom et son rendement moyen sous la colonne qui le nomme",
		'crop/series/static/css/series.css:.series-close-lot .series-close-lot-comment' => "la note d'une série s'ouvre sous son rang, et son éditeur prend toute la largeur du tableau",
		'production/toolbox/static/css/composition.css:.toolbox-composition-quantities-group' => "la bande « Sur l'année » d'un tableau de quantités court au-dessus de ses colonnes, une par taille de panier plus le total, dont le nombre change d'une composition à l'autre",
	];

	const DECLARED = [
		'accounting/bank/static/css/cashflow.css' => 14,
		'accounting/company/static/css/company.css' => 2,
		'accounting/financialYear/static/css/financialYear.css' => 6,
		'accounting/proof/static/css/proof.css' => 8,
		'base/hr/static/css/absence.css' => 1,
		'base/hr/static/css/teammate.css' => 7,
		'base/structure/static/css/action.css' => 1,
		'commercialisation/amap/static/css/contract.css' => 1,
		'commercialisation/amap/static/css/customer.css' => 1,
		'commercialisation/local/static/css/listing.css' => 1,
		'commercialisation/local/static/css/place.css' => 1,
		'commercialisation/payment/static/css/admin.css' => 5,
		'commercialisation/quotation/static/css/quotation.css' => 16,
		'commercialisation/selling/static/css/campaign.css' => 2,
		'commercialisation/selling/static/css/invoice.css' => 6,
		'commercialisation/selling/static/css/order.css' => 3,
		'connector/ediRegister/static/css/transmission.css' => 4,
		'crop/plant/static/css/community.css' => 7,
		'crop/sequence/static/css/sequence.css' => 1,
		'crop/series/static/css/analyze.css' => 1,
		'main/design/static/css/design.css' => 1,
		'main/learning/static/css/learning.css' => 2,
		'main/website/static/css/manage.css' => 3,
		'production/toolbox/static/css/catalog.css' => 6,
		'production/toolbox/static/css/composition.css' => 14,
		'production/toolbox/static/css/fertilization.css' => 15,
		'production/toolbox/static/css/maintenance.css' => 6,
		'production/toolbox/static/css/toolbox.css' => 15,
		'production/toolbox/static/css/treatment.css' => 10,
		'production/trial/static/css/trial.css' => 1,
		'production/work/static/css/routine.css' => 6,
	];

	private array $markup = ['stacks' => [], 'others' => [], 'rows' => [], 'cells' => []];

	public function init() {

		$socle = [];

		foreach(SocleContradictionSentinelTest::SOCLE as $file) {
			$socle[$file] = file_get_contents(\dev\SentinelLib::getRoot().'/'.$file);
		}

		$classes = SocleContradictionSentinelTest::readSocle($socle)['classes'];
		$sheets = [];

		foreach(\dev\SentinelLib::getFiles('.css') as $file => $path) {

			if(SocleContradictionSentinelTest::isPackageSheet($file) and array_key_exists($file, PackageSubjectSentinelTest::EXEMPT) === FALSE) {
				$sheets[$file] = self::readRules(file_get_contents($path), $classes);
			}

		}

		$erased = self::getErased(array_merge(...array_values($sheets)));

		foreach($this->getPhpTokens(['util-table', '<table']) as $file => $tokens) {

			if(self::isPresentation($file) and str_contains($file, '/test/') === FALSE) {
				$this->markup = array_replace_recursive($this->markup, self::readMarkup($tokens, $classes, $erased));
			}

		}

		foreach($sheets as $file => $rules) {

			foreach($rules as $rule) {

				$line = self::getLine($rule, $this->markup, $erased);

				if($line === NULL) {
					continue;
				}

				if(array_key_exists($file.':'.$rule['selector'], self::OWN)) {
					$this->addFoundKey(self::RULE_OWN, $file, $rule['selector'], $line);
				} else {
					$this->addFound(self::RULE, $file, [$line]);
				}

			}

		}

	}

	/**
	 * Les règles d'une feuille qui placent, une par sélecteur déplié, avec leurs composés (`getCompounds()`), la ligne de
	 * leur première déclaration qui compte sur un rang et sur une cellule, et si elles effacent la boite de leur sujet.
	 *
	 * @param array<string, true> $socle les classes que le socle nomme
	 * @return array<int, array{lines: array{rows: int, cells: ?int}, selector: string, compounds: array, erases: bool}>
	 */
	public static function readRules(string $css, array $socle): array {

		$rules = [];

		foreach(\dev\CssLib::parseRules($css) as $rule) {

			$lines = ['rows' => NULL, 'cells' => NULL];
			$erases = FALSE;

			foreach($rule['declarations'] as [$property, $value, $line]) {

				if($property === 'display' and $value === 'contents') {
					$erases = TRUE;
				} else if(in_array($property, self::TRACKS, TRUE)) {
					$lines['rows'] ??= $line;
					continue;
				} else if(
					in_array($property, self::PLACES, TRUE) === FALSE or
					(in_array($property, self::COLUMNS, TRUE) and preg_match(self::PATTERN_COLUMN_NAME, $value) === 1)
				) {
					continue;
				}

				$lines['rows'] ??= $line;
				$lines['cells'] ??= $line;

			}

			if($lines['rows'] === NULL) {
				continue;
			}

			foreach($rule['selectors'] as $selector) {
				$rules[] = ['lines' => $lines, 'selector' => $selector, 'compounds' => self::getCompounds($selector, $socle), 'erases' => $erases];
			}

		}

		return $rules;

	}

	/**
	 * Les composés d'un sélecteur, sans ce qu'un `:not()` ou un `:has()` y nomment. `terms` porte les classes de package de
	 * chaque terme d'un `:is()` ou d'un `:where()`, chacun avec celles du reste du composé.
	 *
	 * @param array<string, true> $socle
	 * @return array<int, array{combinator: string, text: string, terms: array<int, string[]>}>
	 */
	private static function getCompounds(string $selector, array $socle): array {

		$compounds = [];

		foreach(HasSubjectSentinelTest::getCompounds($selector) as [$combinator, $text]) {

			foreach(HasSubjectSentinelTest::getArguments($text, ['not', 'has']) as [, $argument]) {
				$text = str_replace('('.$argument.')', '', $text);
			}

			$terms = [];

			foreach(SocleContradictionSentinelTest::expandSubject($text) as $term) {
				preg_match_all('/\.([A-Za-z0-9_-]+)/', $term, $matches);
				$terms[] = array_values(array_filter($matches[1], fn(string $class) => isset($socle[$class]) === FALSE));
			}

			$compounds[] = ['combinator' => $combinator, 'text' => $text, 'terms' => $terms];

		}

		return $compounds;

	}

	/**
	 * Les classes dont une règle efface la boite.
	 *
	 * @return array<string, true>
	 */
	public static function getErased(array $rules): array {

		$erased = [];

		foreach($rules as $rule) {

			if($rule['erases']) {
				$erased += array_fill_keys(array_merge(...end($rule['compounds'])['terms']), TRUE);
			}

		}

		return $erased;

	}

	/**
	 * Les classes de package qu'un fichier pose sur ses listes et dans ses `util-table-stack` : celles de chaque
	 * `util-table-stack` (`stacks`) et de chaque autre tableau (`others`), une entrée par liste, et celles des rangs et des
	 * cellules.
	 *
	 * @param array<string, true> $socle
	 * @param array<string, true> $erased
	 * @return array{stacks: array<string, string[]>, others: array<string, string[]>, rows: array<string, true>, cells: array<string, true>}
	 */
	public static function readMarkup(array $tokens, array $socle, array $erased): array {

		$markup = ['stacks' => [], 'others' => [], 'rows' => [], 'cells' => []];

		foreach(self::readMethods($tokens) as $html) {

			$elements = self::readElements($html, $erased);
			$stacked = [];

			foreach($elements as $element) {

				if($element['orphan'] !== NULL and preg_grep(self::PATTERN_STACK_CLASS, $element['classes']) !== []) {
					$stacked[$element['orphan']] = TRUE;
				}

			}

			foreach($elements as $element) {

				$classes = array_values(array_filter($element['classes'], fn(string $class) => isset($socle[$class]) === FALSE));

				if($element['isList']) {
					$markup[$element['stacked'] ? 'stacks' : 'others'][implode(' ', $classes)] = $classes;
				} else if($element['part'] !== NULL and ($element['stacked'] ?? isset($stacked[$element['orphan']]))) {
					$markup[$element['part']] += array_fill_keys($classes, TRUE);
				}

			}

		}

		return $markup;

	}

	/**
	 * Le balisage que chaque méthode écrit, les appels aux méthodes de la même classe ouverts.
	 *
	 * @return string[]
	 */
	private static function readMethods(array $tokens): array {

		$names = [];
		$methods = [];

		foreach(self::getFunctions($tokens) as [$start, $end]) {
			$name = self::getFunctionName($tokens, $start);
			$names[] = ($name === '{closure}') ? $name.$start : $name;
			$methods[] = array_slice($tokens, $start, $end - $start);
		}

		$methods = array_combine($names, array_map(fn(array $method) => self::readMethod($method, $names), $methods));

		return array_map(fn(string $name) => self::openCalls($methods[$name], $methods, [$name]), $names);

	}

	/**
	 * @param string[] $names les méthodes de la classe
	 */
	private static function readMethod(array $tokens, array $names): string {

		$html = '';
		$variables = [];

		foreach($tokens as $position => [$type, $text]) {

			$previous = $tokens[$position - 1][0] ?? NULL;
			$next = $tokens[$position + 1][1] ?? NULL;
			$string = self::getString($tokens[$position]);

			if($string !== NULL) {

				// La clé d'un tableau n'est pas du balisage
				if($previous !== '[' or $next !== ']') {
					$html .= stripslashes($string);
				}

			} else if($type === T_VARIABLE and ($next === '=' or $next === '.=')) {
				$variables[$text] = ($next === '=' ? '' : ($variables[$text] ?? '')).self::readClasses($tokens, $position + 2);
			} else if($type === T_VARIABLE) {
				$html .= self::UNKNOWN.($variables[$text] ?? '').self::UNKNOWN;
			} else if($next === '(' and in_array($text, $names, TRUE) and in_array($tokens[$position - 2][1] ?? NULL, ['$this', 'self', 'static'], TRUE)) {
				$html .= self::CALL.$text.self::CALL_END;
			} else if($type !== '.') {
				$html .= self::UNKNOWN;
			}

		}

		return $html;

	}

	/**
	 * Les classes qu'une affectation donne à sa variable, depuis le jeton qui suit le signe égal, ou rien quand elle écrit une
	 * balise.
	 */
	private static function readClasses(array $tokens, int $start): string {

		$classes = '';

		for($i = $start; $tokens[$i][0] !== ';'; $i++) {

			$string = self::getString($tokens[$i]);

			if($string !== NULL and str_contains($string, '<')) {
				return '';
			}

			$classes .= $string ?? ($tokens[$i][0] === '.' ? '' : self::UNKNOWN);

		}

		return $classes;

	}

	/**
	 * @param array<string, string> $methods
	 * @param string[] $opened les méthodes déjà ouvertes, qu'un appel récursif ne rouvre pas
	 */
	private static function openCalls(string $html, array $methods, array $opened): string {

		return preg_replace_callback(
			'/\x02(\w+)\x03/',
			fn(array $call) => in_array($call[1], $opened, TRUE) ? self::UNKNOWN : self::CALL.self::openCalls($methods[$call[1]], $methods, [...$opened, $call[1]]).self::CALL_END,
			$html
		);

	}

	/**
	 * Les éléments d'un balisage, dans l'ordre où ils s'ouvrent : `part` dit si c'est un rang ou une cellule, `placed` s'il
	 * est dans l'un ou l'autre sans qu'une liste s'ouvre entre eux, `stacked` si la liste qui l'entoure est une
	 * `util-table-stack`, `orphan` à quel premier rang il tient quand aucune liste ne l'entoure.
	 *
	 * @param array<string, true> $erased
	 * @return array<int, array{classes: string[], isList: bool, stacked: ?bool, part: ?string, placed: bool, orphan: ?int}>
	 */
	private static function readElements(string $html, array $erased): array {

		$elements = [];
		$opened = [];

		preg_match_all('/<(\/?)([a-z][a-z0-9-]*|\x01+)((?:[^<>"]|"[^"<]*")*)>|\x02|\x03/', $html, $matches, PREG_SET_ORDER);

		foreach($matches as $match) {

			[$text, $closing, $tag, $attributes] = $match + ['', '', self::CALL, ''];

			// Une balise qui se ferme ferme celles restées ouvertes dans la sienne, et la fin d'une méthode celles de la méthode
			if($closing !== '' or $text === self::CALL_END) {

				$position = array_find_key(array_reverse($opened, TRUE), fn(array $element) => $element['tag'] === $tag);

				if($position !== NULL) {
					$opened = array_slice($opened, 0, $position);
				}

				continue;

			}

			$parent = end($opened)['element'] ?? NULL;

			if($text === self::CALL) {
				$opened[] = ['tag' => $tag, 'element' => $parent];
				continue;
			}

			// class="a b", ou 'class' => 'a b' dans les attributs que le code assemble
			preg_match_all('/(?<![\w-])class(?:="([^"]*)"|\x01+([^\x01"]*))/', $attributes, $values);

			$classes = preg_split('/[\s\x01-\x03]+/', implode(' ', [...$values[1], ...$values[2]]), flags: PREG_SPLIT_NO_EMPTY);

			$isStack = in_array('util-table-stack', $classes, TRUE);
			$isList = ($isStack or $tag === 'table' or in_array('util-table', $classes, TRUE));
			$stacked = $isList ? $isStack : ($parent['stacked'] ?? NULL);

			if($tag === 'tr' or array_intersect(self::ROWS, $classes) !== []) {
				$part = 'rows';
			} else if($tag === 'td' or $tag === 'th' or ($parent !== NULL and self::isPlacing($parent, $erased))) {
				$part = 'cells';
			} else if($tag !== 'span' and $stacked !== FALSE and ($parent['placed'] ?? FALSE) === FALSE and preg_grep(self::PATTERN_STACK_CLASS, $classes) !== []) {
				// Une cellule écrite hors de son rang, dans une variable ou en argument, ne se reconnait qu'à sa classe du socle,
				// que porte aussi un mot d'une cellule, en span
				$part = 'cells';
			} else {
				$part = NULL;
			}

			$element = [
				'classes' => $classes,
				'isList' => $isList,
				'stacked' => $stacked,
				'part' => $part,
				'placed' => ($isList === FALSE and ($part !== NULL or ($parent['placed'] ?? FALSE))),
				'orphan' => ($stacked === NULL) ? ($parent['orphan'] ?? ($part === NULL ? NULL : count($elements))) : NULL,
			];

			$elements[] = $element;

			if(in_array($tag, self::VOID, TRUE) === FALSE) {
				$opened[] = ['tag' => $tag, 'element' => $element];
			}

		}

		return $elements;

	}

	/**
	 * Vrai quand les enfants d'un élément se placent dans un rang : le rang, et la cellule effacée.
	 *
	 * @param array<string, true> $erased
	 */
	private static function isPlacing(array $element, array $erased): bool {

		return match($element['part']) {
			'rows' => TRUE,
			'cells' => array_any($element['classes'], fn(string $class) => isset($erased[$class])),
			NULL => FALSE,
		};

	}

	/**
	 * La ligne à laquelle une règle compte, ou `NULL` quand elle ne place rien dans une `util-table-stack`.
	 *
	 * @param array{lines: array{rows: int, cells: ?int}, selector: string, compounds: array, erases: bool} $rule
	 * @param array{stacks: array<string, string[]>, others: array<string, string[]>, rows: array<string, true>, cells: array<string, true>} $markup
	 * @param array<string, true> $erased
	 */
	private static function getLine(array $rule, array $markup, array $erased): ?int {

		$part = self::getPart($rule['compounds'], $markup, $erased);

		return ($part === NULL) ? NULL : $rule['lines'][$part];

	}

	/**
	 * Ce que le sujet d'une règle est dans une `util-table-stack`, `rows` ou `cells`, par sa classe ou par sa place, et `NULL`
	 * ailleurs.
	 *
	 * @param array{stacks: array<string, string[]>, others: array<string, string[]>, rows: array<string, true>, cells: array<string, true>} $markup
	 * @param array<string, true> $erased
	 */
	private static function getPart(array $compounds, array $markup, array $erased): ?string {

		$subject = array_pop($compounds);
		$isStacked = FALSE;

		foreach($compounds as $compound) {

			if(self::isStack($compound, $markup)) {
				$isStacked = TRUE;
			} else if(self::isList($compound, $markup['others'])) {
				return NULL;
			} else if(self::hasClass($compound, array_intersect_key($erased, $markup['cells']))) {
				return 'cells';
			}

		}

		$parent = array_pop($compounds);
		$isChild = ($subject['combinator'] === '>');

		if(self::hasClass($subject, $markup['rows']) or ($isStacked and preg_match(self::PATTERN_ROW, $subject['text']) === 1)) {
			return 'rows';
		}

		if(
			self::hasClass($subject, $markup['cells']) or
			($isChild and self::hasClass($parent, $markup['rows'])) or
			($isStacked and preg_match(self::PATTERN_CELL, $subject['text']) === 1)
		) {
			return 'cells';
		}

		if($isStacked === FALSE or $isChild === FALSE) {
			return NULL;
		}

		// .x-list > :first-child
		if(self::isStack($parent, $markup)) {
			return 'rows';
		}

		// .x-list > .util-table-row > :first-child, .x-list > * > :first-child
		if(preg_match(self::PATTERN_ROW, $parent['text']) === 1 or ($parent['combinator'] === '>' and self::isStack(end($compounds), $markup))) {
			return 'cells';
		}

		return NULL;

	}

	/**
	 * Vrai pour une `util-table-stack` nommée par ses classes de package, ou par celle du socle sous un conteneur de la page.
	 *
	 * @param array{stacks: array<string, string[]>, others: array<string, string[]>, rows: array<string, true>, cells: array<string, true>} $markup
	 */
	private static function isStack(array $compound, array $markup): bool {
		return (preg_match(self::PATTERN_STACK, $compound['text']) === 1 or self::isList($compound, $markup['stacks']));
	}

	/**
	 * @param array<string, true> $classes
	 */
	private static function hasClass(array $compound, array $classes): bool {
		return array_any($compound['terms'], fn(array $term) => array_any($term, fn(string $class) => isset($classes[$class])));
	}

	/**
	 * Vrai quand une des listes porte toutes les classes d'un terme : `.x-list.is-own` ne désigne pas une `.x-list` qui
	 * n'est jamais `is-own`.
	 *
	 * @param array<string, string[]> $lists
	 */
	private static function isList(array $compound, array $lists): bool {
		return array_any($compound['terms'], fn(array $term) => $term !== [] and array_any($lists, fn(array $list) => array_diff($term, $list) === []));
	}

	/**
	 * Les lignes comptées d'une feuille en ligne, face à un balisage en ligne.
	 *
	 * @return int[]
	 */
	private function getLines(string $css, string $php): array {

		$socle = array_fill_keys(['util-table', 'util-table-stack', 'util-table-stack-action', 'util-table-row', 'util-table-head', 'util-deck'], TRUE);

		$rules = self::readRules($css, $socle);
		$erased = self::getErased($rules);
		$markup = self::readMarkup(\dev\SentinelLib::getTokens($php), $socle, $erased);

		return array_values(array_filter(array_map(fn(array $rule) => self::getLine($rule, $markup, $erased), $rules)));

	}

	public function testDetectorProperties(): void {

		$php = <<<'PHP'
			<?php
			class ListUi {
				public function getList(): string {
					$h = '<div class="util-table util-table-stack x-list">';
						$h .= '<div class="util-table-row"><div class="x-name"><b class="x-word">a</b></div><div class="x-price">b</div></div>';
					$h .= '</div>';
					return $h;
				}
			}
			PHP;

		$css = <<<'CSS'
			.x-name { order: 1; }
			.x-name { grid-column: 1 / -1; }
			.x-name { grid-row: 2; }
			.x-name { grid-area: 1 / 2; }
			.x-name { display: contents; }
			.x-list > .util-table-row { grid-template-columns: 1fr auto; }
			.x-name, .x-price { color: red; order: 2; }
			.x-price { display: flex; gap: 1rem; color: red; }
			.x-list { grid-template-columns: 1fr auto; }
			.x-other { order: 1; }
			@media (min-width: 768px) {
				.x-price {
					color: red;
					grid-column: 2;
				}
			}
			CSS;

		$this->assertEquals([1, 2, 3, 4, 5, 6, 7, 7, 14], $this->getLines($css, $php));

		// Sous une cellule effacée, le mot prend la place d'une cellule ; ailleurs il range sa seule cellule
		$this->assertEquals([1, 2, 3], $this->getLines(".x-name { display: contents; }\n.x-word { order: 1; }\n.x-name .x-late { order: 2; }", $php));
		$this->assertEquals([], $this->getLines('.x-word { order: 1; }', $php));

		$css = <<<'CSS'
			.x-name { grid-column: price; }
			.x-name { grid-column: 1 / price; }
			.x-name { grid-column: span 2; }
			.x-name { grid-column: auto; }
			.x-name { display: grid; grid-template-columns: auto 1fr; }
			.x-list > :first-child { grid-template-columns: auto 1fr; }
			.x-list > * > :first-child { grid-template-columns: auto 1fr; }
			.x-list > .util-table-row, .x-name {
				grid-template-columns: auto 1fr;
				order: 1;
			}
			CSS;

		// Une colonne nommée tient à la liste, et la grille interne à la cellule ; les pistes d'un rang placent ses cellules
		$this->assertEquals([2, 3, 4, 6, 9, 10], $this->getLines($css, $php));

	}

	public function testDetectorPosition(): void {

		$php = <<<'PHP'
			<?php
			class ListUi {
				public function getList(): string {
					return '<table class="util-table-stack x-list"><tbody><tr class="x-row"><td class="x-price">a</td></tr></tbody></table>';
				}
				public function getPrices(): string {
					return '<div class="util-table x-list is-own"><div class="util-table-row"><div>a</div></div></div>';
				}
			}
			PHP;

		$css = <<<'CSS'
			.x-list > tbody > tr > :first-child { order: 1; }
			.x-list td:nth-child(2) { order: 1; }
			.x-list > * > * { grid-row: 1; }
			.x-row > .x-late { order: 1; }
			:is(.y-list, .x-list) > tbody > tr { grid-template-columns: 1fr; }
			.x-list tr::before { order: 2; }
			.x-page .util-table-stack > tbody > tr > :last-child { order: 1; }
			.x-row { grid-template-columns: 1fr; }
			.x-page .util-table > .util-table-row > :last-child { order: 1; }
			.x-page .util-table-stack-action > :first-child { order: 1; }
			.x-list.is-own > .util-table-row > .x-price { order: 1; }
			.y-list > tbody > tr > td { order: 1; }
			.x-list .x-late { order: 1; }
			.x-late:not(.x-row) { order: 1; }
			CSS;

		$this->assertEquals([1, 2, 3, 4, 5, 6, 7, 8], $this->getLines($css, $php));

	}

	public function testDetectorMarkup(): void {

		$php = <<<'PHP'
			<?php
			class ListUi {
				public function getList(array $rows): string {
					$class = 'util-table-stack';
					if($rows !== []) {
						$class .= ' x-list';
					}
					$h = '<table class="'.$class.'">';
						foreach($rows as $row) {
							$h .= '<tr>'.$this->getCells($row).'</tr>';
						}
					$h .= '</table>';
					return $h.'<div class="x-after"></div>';
				}
				protected function getCells(array $row): string {
					return '<td '.attrs(['class' => 'x-assembled', 'data-id' => $row['id']]).'></td><td class="'.($row['x-key'] ? 'x-late ' : '').'x-date"></td>';
				}
				public function getAlone(): string {
					return '<div class="util-table-row"><img src="x">'.self::getAction().'<div class="x-alone"><p><b class="util-table-stack-action x-deep">a</b></p></div></div>';
				}
				protected static function getAction(): string {
					$label = '<span>';
					return '<div class="util-table-stack-action"><b>a</div>';
				}
				public function getPassed(): string {
					$price = '<div class="util-table-stack-action x-passed"><b class="x-inner">a</b></div>';
					return new RowUi()->getRow($price);
				}
				public function getLoop(array $rows): string {
					$h = '<div class="util-table-stack-action"><div class="util-table util-table-stack">';
					foreach($rows as $row) {
						$note = '<div class="util-table-stack-action x-note">a</div>';
						$h .= '<div class="util-table-row">'.$note.'</div>';
					}
					return $h.'</div></div>';
				}
				public function getMark(): string {
					return '<span class="util-table-stack-action x-mark">a</span>';
				}
				public function getCalendar(): string {
					$h = '<div class="util-table x-calendar"><div class="util-table-row"><div class="x-day"></div></div></div>';
					$h .= '<div class="x-plan"><div class="x-bed"></div></div>';
					return $h.'<div class="util-table-row"><div class="x-unknown"></div></div>';
				}
			}
			PHP;

		$css = <<<'CSS'
			.x-assembled { order: 1; }
			.x-late { order: 1; }
			.x-date { order: 1; }
			.x-list > * > tr { grid-template-columns: 1fr; }
			.x-alone { order: 1; }
			.x-passed { order: 1; }
			.x-note { order: 1; }
			.x-mark { order: 1; }
			.x-inner { order: 1; }
			.x-deep { order: 1; }
			.x-after { order: 1; }
			.x-key { order: 1; }
			.x-calendar > .util-table-row { grid-template-columns: subgrid; }
			.x-calendar > .util-table-row > .x-day { grid-column: 2; }
			.x-day { grid-column: 2; }
			.x-plan { grid-template-columns: 1fr 1fr; }
			.x-plan > .x-bed { grid-row: 2; }
			.x-unknown { order: 1; }
			CSS;

		$this->assertEquals([1, 2, 3, 4, 5, 6, 7], $this->getLines($css, $php));

	}

	/**
	 * Un balisage que la lecture ne trouverait plus rendrait un compte qui baisse, et une déclaration baissée avec lui.
	 */
	public function testMarkup(): void {

		$lists = count($this->markup['stacks']) + count($this->markup['others']);

		// En somme : un tableau qui prend util-table-stack passe de l'un à l'autre
		$this->assertTrue($lists > 250, 'listes lues dans le balisage, util-table-stack et autres : '.$lists);
		$this->assertTrue(count($this->markup['cells']) > 200, 'classes de cellules lues dans les util-table-stack : '.count($this->markup['cells']));

	}

	public function testStackPlacement(): void {

		$this->assertRatchet(self::RULE, self::DECLARED, 'règle d\'une feuille de package qui place un rang ou une cellule d\'une util-table-stack par order, grid-row, grid-area (aire nommée comprise), display: contents, toute colonne qui n\'est pas un nom seul (auto compris), ou grid-template-columns sur un rang : prendre la variante du socle qui range la cellule ainsi (`php framework/lime.php -e dev design/finder`), ou l\'ajouter à component.css, présentée sur Design.u.php, et la cellule la porte ; une place qu\'une seule liste emploie se déclare dans OWN, `feuille:sélecteur déplié => raison` ; ne pas monter le nombre de DECLARED ; sans CSS changé, une liste de la feuille vient de prendre util-table-stack, et ses places se trient de même ; un compte qui baisse sans règle retirée vient du balisage, la déclaration reste');

	}

	public function testOwn(): void {

		$this->assertDeclared(self::RULE_OWN, self::OWN, 'place qu\'une seule liste emploie, à déclarer dans OWN avec ce qui la rend propre à cette liste, et à retirer avec sa règle');

	}

}
?>
