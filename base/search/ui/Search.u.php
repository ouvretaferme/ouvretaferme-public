<?php
namespace search;

/**
 * « Chercher une page » : le champ au pied de la colonne, la loupe de la barre du haut, et la feuille, ou la page
 * quand l'adresse est rechargée, qui rend les écrans trouvés.
 *
 * Le texte ne sert jamais de motif : il se coupe en mots, et chaque mot se compare au début d'un autre par
 * `str_starts_with()`. Ses petits mots ne comptent pas, et chacun des autres se cherche sous sa forme du singulier
 * (`getQueryWords()`). Quand aucune entrée ne porte tous les mots, la liste rend celles qui en portent une partie,
 * chaque mot comparé alors à un mot entier (`filterPartial()`).
 *
 * Le champ du pied vit dans `<header>`, que la navigation ajax ne réécrit pas : il garde ce qu'on tape pendant
 * que la feuille s'ouvre, et `search.js` le vide quand elle se ferme ou qu'on quitte l'écran.
 */
class SearchUi {

	use \Notifiable;

	/** Les rangs d'un résultat, du plus proche au plus lointain. */
	const RANK_TITLE_START = 0;
	const RANK_TITLE = 1;
	const RANK_TERMS = 2;
	const RANK_PATH = 3;
	const RANK_PREVIEW = 4;
	const RANK_TEXT = 5;

	/**
	 * Les petits mots d'un texte cherché, sans accents, qui ne comptent pas : « mes clients » cherche comme « clients »,
	 * et « l'achat » comme « achat ». Un texte qui n'a qu'eux garde le dernier (`getQueryWords()`).
	 */
	const SMALL_WORDS = ['l', 'd', 'le', 'la', 'les', 'un', 'une', 'des', 'du', 'de', 'au', 'aux', 'et', 'ou', 'mon', 'ma', 'mes', 'notre', 'nos', 'votre', 'vos', 'a', 'en', 'pour', 'par', 'sur', 'avec', 'dans', 'ce', 'ces', 'cette'];

	public function __construct() {
		\Asset::css('search', 'search.css');
		\Asset::js('search', 'search.js');
	}

	public static function url(\structure\Structure $eStructure): string {
		return \structure\StructureUi::urlStructure($eStructure).'/chercher';
	}

	public static function urlQuery(): string {
		return '/search/search:query';
	}

	public static function getPanelId(): string {
		return 'panel-search';
	}

	public static function getResultsId(): string {
		return 'search-results';
	}

	/**
	 * Les écrans que la structure ouvre au membre, chacun sous la forme d'une entrée : le groupe Bureau quand
	 * l'accueil est ouvert, puis les univers du menu, dans l'ordre du menu, puis les cartes des écrans de Paramètres
	 * que le menu ouvre. Rien n'est recopié : chaque liste vient de la méthode qui rend le menu
	 * (`MenuUi::getOpenEntries()`, `PilotageUi::getOpenEntries()`) ou l'écran (`getCardEntries()`), et un
	 * package fermé apporte les siennes par l'événement `getSearchEntries`, sous la garde qui le rend au Bureau.
	 * Une carte qui porte l'adresse et le nom d'une entrée du menu ne sort pas une seconde fois. Une carte nomme dans
	 * `screen` la clé de l'entrée de son écran, que `filter()` place devant elle ; toute autre entrée la laisse à NULL.
	 *
	 * Viennent ensuite, pour un membre, les univers que la structure tient et qu'il n'ouvre pas, sans adresse
	 * (`MenuUi::getClosedUniverses()`) ; leur `accept` et leur `can` disent l'état et le droit, et `reason` à qui les
	 * demander. Une entrée ouverte ne porte `reason` que pour dire qu'elle mène à la découverte de la comptabilité.
	 *
	 * @return array [['key' => …, 'url' => ?string, 'title' => …, 'preview' => …, 'path' => …, 'kind' => …, 'terms' => [], 'accept' => ?\Closure, 'can' => ?\Closure, 'feature' => NULL, 'featureStatus' => NULL, 'screen' => NULL, 'resource' => FALSE, 'text' => FALSE, 'reason' => ?string, 'icon' => …, 'section' => …], …]
	 */
	public function getEntries(\structure\Structure $eStructure): array {

		$entries = [];

		if(\dashboard\DashboardSetting::isEnabled($eStructure)) {

			foreach(new \dashboard\PilotageUi()->getOpenEntries($eStructure) as $name => $entry) {
				$entries[] = self::getEntry([
					'key' => 'dashboard-'.$name,
					'url' => $entry['url'],
					'title' => $entry['label'],
					'path' => s("Bureau"),
					'terms' => $entry['terms'],
					'icon' => \Asset::icon($entry['icon']),
					'section' => 'settings',
				]);
			}

			if(\structure\StructureSetting::hasAccountingApp()) {
				foreach(self::notify('getSearchEntries', $eStructure) as $observed) {
					foreach($observed as $entry) {
						$entries[] = self::getEntry($entry);
					}
				}
			}

		}

		$menuUi = new \structure\MenuUi();
		$universes = $menuUi->getUniverses($eStructure);

		// Sans comptabilité, les écrans de Gestion restent au menu et renvoient à sa découverte : le résultat le dit, et
		// garde l'adresse de son écran. La facturation électronique s'ouvre sans elle, et « Démarrer la comptabilité » est
		// la découverte même.
		$notActivated = ($eStructure->hasAccounting() === FALSE) ? s("La comptabilité n'est pas activée.") : NULL;

		$cards = [];

		foreach($menuUi->getOpenEntries($eStructure) as $entry) {

			$universe = $universes[$entry['universe']][1];
			$path = ($entry['name'] === NULL) ? $universe : $universe.', '.$entry['tabLabel'];

			$key = 'structure-'.$entry['tab'].($entry['name'] === NULL ? '' : '-'.$entry['name']);

			$entries[] = self::getEntry([
				'key' => $key,
				'url' => $entry['url'],
				'title' => $entry['label'],
				// La phrase du menu se montre sous le titre, comme celle d'une carte ; la clé `text` d'une entrée de recherche
				// marque une leçon trouvée par son texte (`getRank()`)
				'preview' => $entry['text'],
				'path' => $path,
				'terms' => $entry['terms'],
				'icon' => $entry['icon'],
				'section' => $entry['universe'],
				'universe' => $entry['universe'],
				'reason' => ($entry['universe'] === 'accounting' and $entry['tab'] !== 'invoicing' and $key !== 'structure-accounting-start') ? $notActivated : NULL,
			]);

			array_push($cards, ...$this->getCardEntries($eStructure, $entry['tab'], $entry['name'], $key, $entry['url'], $path.', '.$entry['label']));

		}

		$signature = fn(array $entry): string => $entry['url'].' '.implode(' ', self::getWords($entry['title']));
		$signatures = array_map($signature, $entries);

		foreach($cards as $card) {
			if(in_array($signature($card), $signatures, TRUE) === FALSE) {
				$entries[] = $card;
			}
		}

		// Un univers que la structure tient et que le membre n'ouvre pas sort sans lien, avec à qui le demander. Seul un
		// membre le reçoit : l'élève d'une ferme école ou le lecteur d'une production partagée n'a personne de l'équipe
		// à qui s'adresser, ni à apprendre ce que tient une ferme qui n'est pas la sienne.
		if($eStructure->isMember()) {

			foreach($menuUi->getClosedUniverses($eStructure) as $universe => [$icon, $label, $terms, $accept]) {

				$entries[] = self::getEntry([
					'key' => 'structure-closed-'.$universe,
					'url' => NULL,
					'title' => $label,
					'path' => '',
					// Un grand menu n'est ni un écran, ni une leçon, ni une question : la carte ne porte pas de nature
					'kind' => '',
					'terms' => $terms,
					'icon' => $icon,
					'section' => 'muted',
					'accept' => $accept,
					'can' => fn(\structure\Structure $e): bool => array_key_exists($universe, new \structure\MenuUi()->getUniverses($e)),
					'reason' => s("Demandez l'accès à un administrateur de votre structure."),
				]);

			}

		}

		return $entries;

	}

	/**
	 * L'entrée est-elle un écran où l'on travaille : un écran qui a une adresse et s'ouvre tel quel (sans `reason`, qui
	 * mènerait à la découverte de la comptabilité), ni une carte de Paramètres ou d'Exporter (`screen`), ni une
	 * ressource d'aide, ni un écran de l'univers Paramètres. Le Bureau en est.
	 */
	public static function isWorkScreen(array $entry): bool {

		return (
			$entry['url'] !== NULL and
			$entry['reason'] === NULL and
			$entry['screen'] === NULL and
			$entry['resource'] === FALSE and
			$entry['universe'] !== 'settings'
		);

	}

	/** L'entrée mène-t-elle à un écran ouvert au lecteur : ni l'état ni le droit ne la ferme. */
	public static function isOpen(array $entry, \structure\Structure $eStructure): bool {

		return (
			($entry['accept'] === NULL or ($entry['accept'])($eStructure)) and
			($entry['can'] === NULL or ($entry['can'])($eStructure))
		);

	}

	/**
	 * Les cartes de l'écran de Paramètres où mène l'entrée de menu `$tab`/`$name`, chacune en entrée, quand le membre
	 * ouvre cet écran. La garde est celle que la page de l'écran valide, écrite ici une fois par écran ; celle de
	 * chaque carte vient de la liste que l'écran lit lui-même.
	 *
	 * La recherche se rejoue à chaque lettre tapée et ne lit pas la base de la structure pour ses cartes : les listes et
	 * leurs gardes ne lisent que la base commune (la structure, sa configuration). Une carte dont l'adresse lirait la
	 * base de la structure la porte en fonction, que seul l'écran appelle, et son entrée mène à l'écran (`$url`). Une
	 * carte d'Exporter est un téléchargement : son entrée mène aussi à l'écran, à la hauteur de la carte (son ancre),
	 * jamais au fichier. Une page que sa liste
	 * marque `search` à FALSE ne sort pas : celle des journaux dépend de l'exercice vu, qui se lit dans la base de la
	 * structure.
	 */
	private function getCardEntries(\structure\Structure $eStructure, string $tab, ?string $name, string $screen, string $url, string $path): array {

		[$prefix, $pages] = match($tab.'/'.$name) {
			'feature/settings-production' => ['structure-card-production', $eStructure->canManage() ? \structure\StructureUi::getSettingsProductionPages($eStructure) : []],
			'feature/settings-commercialisation' => ['structure-card-commercialisation', $eStructure->canSettingsCommercialisation() ? \structure\StructureUi::getSettingsCommercialisationPages($eStructure) : []],
			'feature/settings-accounting' => ['company-card', $eStructure->canManageAccounting() ? \company\CompanyUi::getSettingsPages($eStructure) : []],
			'data/export' => ['structure-card-export', $eStructure->canPersonalData() ? \structure\StructureUi::getExportPages($eStructure) : []],
			'data/import' => ['structure-card-import', $eStructure->canManage() ? \structure\StructureUi::getImportPages($eStructure) : []],
			default => [NULL, []],
		};

		$entries = [];

		foreach($pages as $key => $page) {

			$page += \structure\StructureUi::getSettingsPageDefaults();

			if($page['search'] === FALSE) {
				continue;
			}

			// Une carte d'Exporter mène à sa place sur l'écran, que son ancre désigne, et jamais au fichier
			if($prefix === 'structure-card-export') {
				$page['url'] = $url.'#'.\structure\StructureUi::getExportAnchor($key);
			}

			$entries[] = self::getEntry([
				'key' => $prefix.'-'.$key,
				'url' => ($page['url'] instanceof \Closure) ? $url : $page['url'],
				'title' => $page['title'],
				'preview' => $page['text'],
				'path' => $path,
				'terms' => $page['terms'],
				'icon' => ($page['logo'] !== NULL) ? $page['logo'] : \Asset::icon($page['icon']),
				'section' => $page['domain'],
				'screen' => $screen,
				'file' => in_array($prefix, ['structure-card-export', 'structure-card-import'], TRUE),
			]);

		}

		return $entries;

	}

	/**
	 * Les entrées qui répondent à `$query`, rangées : celles dont le titre commence par le premier mot, puis
	 * celles dont le titre porte chaque mot, puis les mots-clés, puis le chemin, puis la phrase sous le titre, et
	 * l'alphabet du titre dans chaque groupe. Dans un groupe, un écran de Paramètres sort au plus tard juste avant la
	 * première de ses cartes (`screen`), sans déplacer les autres, et une ressource d'aide après les écrans. Les
	 * leçons trouvées par leur seul texte viennent en dernier. Un texte sans mot ne trouve rien.
	 *
	 * Quand aucune entrée ne porte tous les mots, ce sont celles qui en portent une partie, chacune marquée `partial`
	 * (`filterPartial()`).
	 *
	 * Appelée par la vue et non par la page : les entrées sont des libellés que seules les Ui du menu rendent, et
	 * une Ui instanciée par la page, qui tourne avant le gabarit, poserait ses scripts avant ceux du cadriciel. Les
	 * ressources d'aide, que la page a lues (`LessonLib::getWrittenTutorial()`, `FaqLib::getPublishedQuestionsByCommunity()`,
	 * `LessonLib::getExcerpts()`), deviennent ici des entrées.
	 */
	public function find(\structure\Structure $eStructure, string $query, \Collection $cLesson = new \Collection(), \Collection $cFaq = new \Collection(), array $excerpts = []): array {

		$words = self::getQueryWords($query);

		if($words === []) {
			return [];
		}

		$entries = array_merge($this->getEntries($eStructure), self::getResourceEntries($cLesson, $cFaq, $excerpts, $words));

		$results = self::filter($entries, $query);

		return ($results === []) ? self::filterPartial($entries, $query) : $results;

	}

	/**
	 * Les ressources d'aide en entrées : une par leçon des tutoriels et de l'aide, une par article de l'aide à la
	 * comptabilité (`Course::isArticles()`), qui mène à la section où est le mot, une par question de la FAQ.
	 *
	 * Leurs textes sont écrits par des auteurs, et non par le produit : ils s'encodent ici, à la conversion, et
	 * `getResults()` les rend tels quels comme les autres. Le rapprochement n'en souffre pas, `getWords()` lisant le
	 * texte sous ses entités.
	 *
	 * Une leçon que ni son nom, ni son module, ni son objectif ne trouvent sort par son texte (`$excerpts`), l'extrait
	 * à la place de l'objectif, au dernier rang, et au plus `TUTORIAL_SEARCH_TEXT_MAX`, comme sur `/tutoriels`.
	 */
	private static function getResourceEntries(\Collection $cLesson, \Collection $cFaq, array $excerpts, array $words): array {

		$entries = [];
		$texts = 0;

		// Le texte d'une leçon ne sort que si rien d'autre ne l'a trouvée, et dans la limite de la recherche de /tutoriels
		$getText = function(\learning\Lesson $eLesson, array $entry) use($excerpts, $words, &$texts): ?string {

			if(
				self::getRank($entry, $words) !== NULL or
				array_key_exists($eLesson['id'], $excerpts) === FALSE or
				$texts >= \learning\LearningSetting::TUTORIAL_SEARCH_TEXT_MAX
			) {
				return NULL;
			}

			$texts++;

			return $excerpts[$eLesson['id']];

		};

		// La couleur de la phase est facultative : une leçon sans phase ou d'une phase neutre prend celle de la marque
		$getSection = fn(\learning\Lesson $eLesson): string => (
			($eLesson['chapter']['phase']->empty() or $eLesson['chapter']['phase']['color'] === NULL) ? 'brand' : $eLesson['chapter']['phase']['color']
		);

		$lessonsByArticle = [];

		foreach($cLesson as $eLesson) {

			if($eLesson['course']->isArticles()) {
				$lessonsByArticle[$eLesson['chapter']['id']][] = $eLesson;
				continue;
			}

			$entry = self::getEntry([
				'key' => 'learning-lesson-'.$eLesson['id'],
				'url' => \learning\LessonUi::url($eLesson),
				'title' => encode($eLesson['name']),
				'preview' => ($eLesson['objective'] === NULL) ? '' : encode($eLesson['objective']),
				// Le module seul : un mot de la formation trouverait d'un coup toutes ses leçons, sans que le résultat
				// montre pourquoi
				'path' => encode($eLesson['chapter']['name']),
				'kind' => s("Leçon"),
				'icon' => \Asset::icon('mortarboard'),
				'section' => $getSection($eLesson),
				'feature' => $eLesson['feature'],
				'featureStatus' => $eLesson['featureStatus'],
				'resource' => TRUE,
			]);

			$text = $getText($eLesson, $entry);

			if($text !== NULL) {
				$entry['preview'] = encode($text);
				$entry['text'] = TRUE;
			}

			$entries[] = $entry;

		}

		foreach($lessonsByArticle as $lessons) {

			$eChapter = $lessons[0]['chapter'];

			$entry = self::getEntry([
				'key' => 'learning-article-'.$eChapter['id'],
				'url' => \learning\HelpArticleUi::urlChapter($eChapter),
				'title' => encode($eChapter['name']),
				'preview' => ($eChapter['summary'] === NULL) ? '' : encode($eChapter['summary']),
				'path' => '',
				'kind' => s("Aide à la comptabilité"),
				'icon' => \Asset::icon('newspaper'),
				'section' => 'accounting',
				'resource' => TRUE,
			]);

			// L'article se trouve par son nom ou sa phrase, sinon par le nom d'une section, qui devient un mot-clé et
			// mène à la section, les mots pouvant se partager entre l'article et elle, sinon par le texte d'une section
			if(self::getRank($entry, $words) === NULL) {

				foreach($lessons as $eLesson) {

					if(self::getRank(['terms' => [$eLesson['name']]] + $entry, $words) !== NULL) {
						$entry['terms'] = [$eLesson['name']];
						$entry['url'] = \learning\HelpArticleUi::urlLesson($eLesson);
						break;
					}

				}

			}

			if($entry['terms'] === []) {

				foreach($lessons as $eLesson) {

					$text = $getText($eLesson, $entry);

					if($text !== NULL) {
						$entry['preview'] = encode($text);
						$entry['text'] = TRUE;
						$entry['url'] = \learning\HelpArticleUi::urlLesson($eLesson);
						break;
					}

				}

			}

			$entries[] = $entry;

		}

		foreach($cFaq as $eFaq) {

			$entries[] = self::getEntry([
				'key' => 'learning-faq-'.$eFaq['id'],
				'url' => '/faq#faq-'.$eFaq['id'],
				'title' => encode($eFaq['question']),
				'path' => '',
				'kind' => s("Question"),
				'terms' => ($eFaq['keywords'] === NULL) ? [] : [$eFaq['keywords']],
				'icon' => \Asset::icon('question-circle'),
				'section' => 'brand',
				'resource' => TRUE,
			]);

		}

		return $entries;

	}

	/** Les entrées de `$entries` qui répondent à `$query`, rangées comme `find()` le dit. */
	public static function filter(array $entries, string $query): array {

		$words = self::getQueryWords($query);

		if($words === []) {
			return [];
		}

		// Chaque résultat se range sur [rang, titre, écran, 0 pour l'écran et 1 sinon]
		$found = [];
		$firstCard = [];

		foreach($entries as $entry) {

			$rank = self::getRank($entry, $words);

			if($rank === NULL) {
				continue;
			}

			$title = implode(' ', self::getWords($entry['title']));

			if($entry['screen'] === NULL) {
				$found[] = [$rank, $title, '', 1, $entry];
			} else {

				$found[] = [$rank, $title, $entry['screen'], 1, $entry];

				$group = $rank."\0".$entry['screen'];

				if(array_key_exists($group, $firstCard) === FALSE or $title < $firstCard[$group]) {
					$firstCard[$group] = $title;
				}

			}

		}

		// À rang égal, l'écran prend le premier de son titre et de celui de sa première carte, et sort donc au plus tard
		// juste avant la première de ses cartes ; sa clé le range devant elles toutes : une entrée d'un autre écran ou
		// sans écran, de même titre, ne s'intercale pas
		foreach($found as $position => [$rank, $title, , , $entry]) {

			$group = $rank."\0".$entry['key'];

			if(array_key_exists($group, $firstCard)) {
				$found[$position][1] = min($title, $firstCard[$group]);
				$found[$position][2] = $entry['key'];
				$found[$position][3] = 0;
			}

		}

		// Quand le texte trouve un écran de travail, une carte d'Exporter ou d'Importer (`file`) passe après les écrans et
		// les autres cartes trouvés : elle prend le rang du plus lointain d'entre eux, et vient derrière eux à ce rang. Sans
		// écran de travail trouvé, « exporter » par exemple, elle garde son rang, et l'écran Exporter reste devant ses cartes
		$hasWorkScreen = FALSE;
		$lastRank = NULL;

		foreach($found as [$rank, , , , $entry]) {

			$hasWorkScreen = ($hasWorkScreen or self::isWorkScreen($entry));

			if($entry['file'] === FALSE and $entry['resource'] === FALSE) {
				$lastRank = max($lastRank ?? $rank, $rank);
			}

		}

		$workRank = $hasWorkScreen ? $lastRank : NULL;

		$getKey = function(array $result) use($workRank): array {

			$entry = $result[4];
			$after = ($entry['file'] and $workRank !== NULL);

			return [$after ? max($result[0], $workRank) : $result[0], $entry['resource'], $after, ...array_slice($result, 1, 3)];

		};

		// À rang égal, les écrans passent avant les ressources d'aide, et ce départage reste entier dans chacun des deux
		usort($found, fn(array $a, array $b) => $getKey($a) <=> $getKey($b));

		return array_column($found, 4);

	}

	/**
	 * Les entrées qui portent une partie des mots de `$query`, quand aucune ne les porte tous (`find()`), chacune
	 * marquée `partial` : la liste le dit au-dessus des résultats. Il y faut deux mots au moins, petits mots retirés ;
	 * un seul mot qui ne trouve rien ne trouve rien.
	 *
	 * Chaque mot se compare ici à un mot entier de l'entrée (`getWholeWord()`), et non à son début : la personne a fini
	 * de taper, et le début d'un mot rapprocherait ce qui n'a rien à voir, « jour » de « journal » dans « commandes du
	 * jour ».
	 *
	 * Les entrées se rangent par le nombre de mots qu'elles portent, puis celles qui ont une adresse avant un univers
	 * fermé, pour qu'Entrée ouvre un écran, puis les écrans avant les ressources d'aide et avant les cartes de Paramètres
	 * (`screen`), qu'un mot de leur titre ferait passer devant l'écran qui porte ce mot dans ses mots-clés (« commandes du
	 * jour » rendrait l'export des commandes en PDF avant Ventes), puis par le rang de `getRank()`
	 * sur les mots qu'elles portent, puis par l'alphabet du titre. Une leçon y entre par son nom, son module et son
	 * objectif : celle que son seul texte trouverait sort déjà de `filter()`, son extrait portant le texte entier.
	 */
	public static function filterPartial(array $entries, string $query): array {

		$words = array_values(array_diff(self::getWords($query), self::SMALL_WORDS));

		if(count($words) < 2) {
			return [];
		}

		$found = [];

		foreach($entries as $entry) {

			$wordsFound = self::getFound($entry, $words);

			if($wordsFound === []) {
				continue;
			}

			// Un mot comparé entier peut ne pas commencer le mot de l'entrée (« journal » et « journaux ») : le rang retombe
			// alors sur celui de la phrase, le plus lointain des champs comparés
			$rank = self::getRank($entry, array_map(self::getSingular(...), $wordsFound)) ?? self::RANK_PREVIEW;

			$found[] = [-count($wordsFound), $entry['url'] === NULL, $entry['resource'], $entry['screen'] !== NULL, $rank, implode(' ', self::getWords($entry['title'])), ['partial' => TRUE] + $entry];

		}

		usort($found, fn(array $a, array $b) => array_slice($a, 0, 6) <=> array_slice($b, 0, 6));

		return array_column($found, 6);

	}

	/**
	 * Les mots de `$words`, tels que tapés et sans petits mots, que l'entrée porte entiers dans son titre, ses mots-clés,
	 * son chemin ou sa phrase.
	 */
	public static function getFound(array $entry, array $words): array {

		$candidates = array_merge(
			self::getWords($entry['title']),
			self::getWords(implode(' ', $entry['terms'])),
			self::getWords($entry['path']),
			self::getWords($entry['preview'])
		);

		$keys = array_map(self::getWholeWord(...), $candidates);

		return array_values(array_filter($words, fn(string $word) => in_array(self::getWholeWord($word), $keys, TRUE)));

	}

	/**
	 * La forme sous laquelle deux mots entiers se comparent : celle de `getSingular()`, qui rend un début de mot, puis
	 * le singulier des pluriels en « -aux » ramené à ce même début. `getSingular()` rend « journa » pour « journaux »,
	 * « burea » pour « bureaux » et « trava » pour « travaux » : « -al », « -eau » et « -ail » perdent donc leur fin.
	 */
	public static function getWholeWord(string $word): string {

		$word = self::getSingular($word);

		if(mb_strlen($word) <= 3) {
			return $word;
		}

		foreach(['al' => 1, 'eau' => 1, 'ail' => 2] as $ending => $cut) {
			if(str_ends_with($word, $ending)) {
				return mb_substr($word, 0, -$cut);
			}
		}

		return $word;

	}

	/**
	 * Le rang d'une entrée pour ces mots, NULL quand un mot ne commence aucun de ses mots.
	 */
	public static function getRank(array $entry, array $words): ?int {

		// Une leçon que son nom, son module et son objectif ne trouvent pas sort par son texte (`getResourceEntries()`),
		// et vient donc après toutes les autres
		if($entry['text']) {
			return self::RANK_TEXT;
		}

		$title = self::getWords($entry['title']);
		$terms = self::getWords(implode(' ', $entry['terms']));
		$path = self::getWords($entry['path']);
		$preview = self::getWords($entry['preview']);

		$isIn = function(array $haystack) use($words): bool {

			foreach($words as $word) {

				$found = FALSE;

				foreach($haystack as $candidate) {
					if(str_starts_with($candidate, $word)) {
						$found = TRUE;
						break;
					}
				}

				if($found === FALSE) {
					return FALSE;
				}

			}

			return TRUE;

		};

		if($isIn($title)) {
			return ($title !== [] and str_starts_with($title[0], $words[0])) ? self::RANK_TITLE_START : self::RANK_TITLE;
		}

		if($isIn(array_merge($title, $terms))) {
			return self::RANK_TERMS;
		}

		if($isIn(array_merge($title, $terms, $path))) {
			return self::RANK_PATH;
		}

		// La phrase vient en dernier : ses mots sont nombreux et courants, et elle n'ajoute que des résultats, sans
		// déplacer ceux que le titre, les mots-clés ou le chemin ont trouvés.
		if($isIn(array_merge($title, $terms, $path, $preview))) {
			return self::RANK_PREVIEW;
		}

		return NULL;

	}

	/**
	 * Les mots d'un texte, en minuscules et sans accents. Un texte du produit peut arriver en HTML (une entité,
	 * une balise de mise en forme) : seul son texte compte.
	 */
	public static function getWords(string $text): array {

		$text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return preg_split('/[^\p{L}\p{N}]+/u', self::normalize($text), -1, PREG_SPLIT_NO_EMPTY);

	}

	/**
	 * Les mots qu'un texte cherché demande de trouver : ceux de `getWords()`, sans les petits mots (`SMALL_WORDS`), et
	 * chacun ramené au singulier. Comme un mot se compare au début d'un autre, « achat » trouve déjà « achats » ; ramené
	 * au singulier, « achats » trouve aussi « achat ». Les mots d'une entrée restent tels quels.
	 *
	 * Un petit mot n'est retiré qu'à côté d'un autre mot : tapé seul, « ma » reste le début de « marchés ». Un texte fait
	 * de seuls petits mots garde le dernier tel quel, celui que la personne est en train de taper.
	 */
	public static function getQueryWords(string $query): array {

		$all = self::getWords($query);
		$words = array_values(array_diff($all, self::SMALL_WORDS));

		if($words === []) {
			return array_slice($all, -1);
		}

		return array_map(self::getSingular(...), $words);

	}

	/**
	 * Le début commun d'un mot et de son singulier, par les terminaisons courantes du pluriel, sur un mot de plus de
	 * trois lettres : « -aux » perd « ux » (« journaux » rend « journa », début de « journal »), « -s » se retire, et
	 * « -x » après un « u » (« jeux »). « prix », « bus » et « mois » sortent inchangés ou au début d'eux-mêmes.
	 */
	public static function getSingular(string $word): string {

		if(mb_strlen($word) <= 3) {
			return $word;
		}

		if(str_ends_with($word, 'aux')) {
			return mb_substr($word, 0, -2);
		}

		if(str_ends_with($word, 's') or str_ends_with($word, 'ux')) {
			return mb_substr($word, 0, -1);
		}

		return $word;

	}

	/** En minuscules et sans accents, comme `thirdParty\CsvLib::getCollationKey()`. */
	public static function normalize(string $text): string {

		return mb_strtolower(preg_replace('/\p{Mn}/u', '', \Normalizer::normalize($text, \Normalizer::FORM_D)));

	}

	/**
	 * Une entrée complète : ce que la source ne dit pas prend sa valeur par défaut, un écran sans aperçu ni
	 * fonctionnalité, que sa source a déjà gardé. Le titre est le nom seul, sans cachet ni balise : chaque source rend
	 * le sien ainsi, comme le Bureau qui pose son cachet au rendu et non dans le libellé (`SearchEntries` le vérifie).
	 * Une leçon y joint l'état de sa fonctionnalité pour le lecteur (`featureStatus`), dont le cachet suit le titre.
	 * `resource` marque une ressource d'aide, `text` une leçon trouvée par son seul texte (`getResourceEntries()`).
	 * `reason` est la phrase sous le résultat qui dit pourquoi l'écran ne s'ouvre pas tel quel : elle ne se cherche pas,
	 * le nom de la structure qu'elle porte ferait sortir chaque entrée qui l'a. `universe` est l'univers d'une entrée du
	 * menu, NULL pour toute autre. `file` marque une carte d'Exporter ou d'Importer, qui passe après les écrans de
	 * travail (`filter()`). `partial` marque une entrée qui ne porte qu'une partie des mots cherchés (`filterPartial()`).
	 */
	public static function getEntry(array $entry): array {

		$entry += [
			'preview' => '',
			'kind' => s("Écran"),
			'terms' => [],
			'accept' => NULL,
			'can' => NULL,
			'feature' => NULL,
			'featureStatus' => NULL,
			'screen' => NULL,
			'resource' => FALSE,
			'text' => FALSE,
			'reason' => NULL,
			'universe' => NULL,
			'file' => FALSE,
			'partial' => FALSE,
		];

		return $entry;

	}

	/** Le champ du pied de la colonne, rempli du texte cherché quand la page est celle de la recherche. */
	public function getFootField(\structure\Structure $eStructure, ?string $query): string {

		return $this->getField($eStructure, $query, s("Chercher une page"), 'foot', 'structure-nav-find');

	}

	/** La loupe de la barre du haut, qui ouvre la feuille sous la colonne. */
	public function getNavButton(\structure\Structure $eStructure): string {

		$h = '<div class="structure-nav-search">';
			$h .= '<a href="'.self::url($eStructure).'" class="nav-item">'.\Asset::icon('search').'</a>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * La feuille, ouverte par la loupe ou par la première lettre tapée au pied de la colonne. Avec la colonne,
	 * elle se pose à sa droite et le champ du pied la tient, celui de la feuille n'est donc pas rendu visible.
	 */
	public function getPanel(\structure\Structure $eStructure, string $query, string $received, \Collection $cLesson, \Collection $cFaq, array $excerpts, bool $all, bool $hasFaq): \Panel {

		return new \Panel(
			id: self::getPanelId(),
			title: s("Chercher une page"),
			dialogOpen: '<div class="panel-dialog search-panel-dialog">',
			body: $this->getBody($eStructure, $query, $received, $cLesson, $cFaq, $excerpts, $all, $hasFaq),
			attributes: ['class' => 'search-panel']
		);

	}

	/** Le corps de la feuille et de la page : le champ sous la colonne, puis les résultats. */
	public function getBody(\structure\Structure $eStructure, string $query, string $received, \Collection $cLesson, \Collection $cFaq, array $excerpts, bool $all, bool $hasFaq): string {

		$h = $this->getField($eStructure, $query, s("Chercher une page"), 'body', 'search-field');
		$h .= '<div id="'.self::getResultsId().'">';
			$h .= $this->getList($eStructure, $query, $received, $cLesson, $cFaq, $excerpts, $all, $hasFaq);
		$h .= '</div>';

		return $h;

	}

	/**
	 * La liste d'un texte, que la feuille, la page et chaque lettre tapée rendent : les `SearchSetting::RESULTS_FIRST`
	 * premiers résultats et le lien qui redemande les autres, ou tous quand on les a demandés (`$all`). Les résultats
	 * viennent de `find()`, le chemin que les tests du classement éprouvent.
	 */
	public function getList(\structure\Structure $eStructure, string $query, string $received, \Collection $cLesson, \Collection $cFaq, array $excerpts, bool $all, bool $hasFaq): string {

		// Sans texte, la feuille s'ouvre sur son seul champ, sans rien construire
		if($query === '') {
			return '';
		}

		$results = $this->find($eStructure, $query, $cLesson, $cFaq, $excerpts);

		$moreUrl = $all ? NULL : self::urlQuery().'?'.http_build_query(['id' => $eStructure['id'], 'q' => $query, 'all' => 1]);

		// Les exemples se cherchent parmi les entrées, reconstruites seulement quand rien n'a répondu
		$examples = ($results === []) ? self::getExamples($eStructure, $this->getEntries($eStructure)) : [];

		return $this->getResults($query, $results, $examples, $hasFaq, $moreUrl, $received);

	}

	/**
	 * Les exemples de la phrase « rien trouvé » dont le premier résultat est un écran de travail ouvert au lecteur
	 * (`isWorkScreen()`), deux au plus. Ils sont écrits ici, dans l'ordre où on les propose : une phrase qui proposerait
	 * un mot sans résultat ferait tourner en rond, et un mot qui mènerait d'abord à un réglage ou à un export
	 * apprendrait un détour.
	 */
	public static function getExamples(\structure\Structure $eStructure, array $entries): array {

		$open = array_values(array_filter($entries, fn(array $entry) => self::isOpen($entry, $eStructure)));

		$examples = [];

		foreach([s("ventes"), s("factures"), s("planning"), s("clients"), s("assolement"), s("banque"), s("synthèse"), s("produits"), s("tableau de bord")] as $example) {

			$results = self::filter($open, $example);

			if($results !== [] and self::isWorkScreen($results[0])) {
				$examples[] = $example;
			}

			if(count($examples) === 2) {
				break;
			}

		}

		return $examples;

	}

	/** Les résultats que la liste montre : tous quand on les a demandés, sinon les premiers, dans l'ordre de `filter()`. */
	public static function getShown(array $results, bool $all): array {

		return $all ? $results : array_slice($results, 0, SearchSetting::RESULTS_FIRST);

	}

	/**
	 * Les résultats d'un texte : rien sans texte, le nombre puis les cartes, ou ce qu'il faut essayer quand rien
	 * ne répond. Avec `$moreUrl`, la liste s'arrête aux `SearchSetting::RESULTS_FIRST` premiers et le lien redemande
	 * le reste, que la réponse met à la place de la liste : la suite ne part pas à chaque lettre.
	 */
	public function getResults(string $query, array $results, array $examples, bool $hasFaq, ?string $moreUrl = NULL, ?string $received = NULL): string {

		if($query === '') {
			return '';
		}

		if($results === []) {

			$h = '<div class="util-block util-block-empty">';
				$h .= '<h3>'.s("Aucune page trouvée pour «&nbsp;{value}&nbsp;»", encode($query)).'</h3>';
				$h .= '<p>'.match(count($examples)) {
					0 => s("Cherchez une page par son nom."),
					1 => s("Cherchez une page par son nom, par exemple «&nbsp;{value}&nbsp;».", $examples[0]),
					2 => s("Cherchez une page par son nom, par exemple «&nbsp;{first}&nbsp;» ou «&nbsp;{second}&nbsp;».", ['first' => $examples[0], 'second' => $examples[1]]),
				}.'</p>';
				if($hasFaq) {
					$h .= '<a href="/faq" class="btn btn-outline-primary">'.\Asset::icon('question-circle').' '.s("Questions fréquentes").'</a>';
				}
			$h .= '</div>';

			return $h;

		}

		$count = count($results);

		$shown = self::getShown($results, $moreUrl === NULL);

		$h = '';

		// Une liste rendue par `filterPartial()` ne porte que des entrées marquées
		if($results[0]['partial']) {
			$h .= \main\DesignUi::getCallout('info', p("Aucune page ne contient tous ces mots, celle-ci en contient une partie.", "Aucune page ne contient tous ces mots, celles-ci en contiennent une partie.", $count));
		}

		$h .= '<div class="util-label mb-1">'.p("{value} résultat", "{value} résultats", $count).'</div>';

		// `data-search-list` porte le texte que le champ a envoyé, avant que `SearchLib::getQuery()` le coupe : Entrée
		// n'ouvre le premier résultat que si la liste est celle du texte du champ, comparé tel quel
		$h .= '<div class="util-stack util-stack-xs" data-search-list="'.encode($received ?? $query).'">';

			// Les champs d'une entrée se rendent tels quels, sans `encode()` : ce sont des chaînes du produit, déjà en
			// HTML, que la source écrit (menu, Bureau, cartes de Paramètres dont le logo SumUp, répondants de
			// `getSearchEntries`). Une source qui y pose un texte écrit par quelqu'un, nom de leçon, question de la FAQ,
			// extrait, nom de client, l'encode à sa conversion en entrée, comme `getResourceEntries()`.
			foreach($shown as $entry) {

				$kicker = ($entry['kind'] === '' ? '' : '<span class="badge badge-outline">'.$entry['kind'].'</span>').($entry['path'] === '' ? '' : '<span>'.$entry['path'].'</span>');
				$kicker = ($kicker === '') ? '' : '<div class="util-deck-kicker">'.$kicker.'</div>';
				$visual = '<div class="util-icon util-icon-round util-icon-'.$entry['section'].'">'.$entry['icon'].'</div>';
				$title = $entry['title'].\structure\FeatureUi::getStatusStamp($entry['featureStatus']);
				// La raison se lit dans un paragraphe à elle, sous la phrase de l'écran quand il y en a une, à sa taille et dans
				// son gris. Le cadenas marque la seule carte fermée : une raison sous une carte qui s'ouvre ne le porte pas
				$text = [$entry['preview'], ($entry['reason'] === NULL) ? '' : ($entry['url'] === NULL ? \Asset::icon('lock').' ' : '').$entry['reason']];

				// Une page fermée est une valeur figée : du texte, sans lien ni flèche
				if($entry['url'] === NULL) {
					$h .= '<div class="util-deck" data-search-result="'.$entry['key'].'">';
						$h .= \main\DesignUi::getDeckHeadVisual($visual, $title, $text, kicker: $kicker);
					$h .= '</div>';
				} else {
					$h .= '<a href="'.$entry['url'].'" class="util-deck" data-search-result="'.$entry['key'].'">';
						$h .= \main\DesignUi::getDeckHeadVisual($visual, $title, $text, 'chevron-right', kicker: $kicker);
					$h .= '</a>';
				}

			}

		$h .= '</div>';

		if($count > count($shown)) {
			// Le lien passe par `SearchField.more()`, sous l'époque des lectures de la liste : sa réponse ne s'écrit pas
			// sur un texte retapé ni sur l'écran d'un résultat ouvert entre-temps
			$h .= '<div class="util-mores"><a data-search-all="'.encode($moreUrl).'" data-query="'.encode($query).'" class="util-more">'.p("Voir l'autre", "Voir les {value} autres", $count - count($shown)).'</a></div>';
		}

		return $h;

	}

	private function getField(\structure\Structure $eStructure, ?string $query, string $placeholder, string $place, string $class): string {

		$form = new \util\FormUi(['columns' => 1]);

		$h = $form->openUrl(self::url($eStructure), [
			'method' => 'get',
			'class' => $class,
			'data-search-field' => $place,
			'data-structure' => $eStructure['id'],
			'data-query-url' => self::urlQuery(),
		]);

			$h .= $form->text('q', $query, [
				'prepend' => \Asset::icon('search'),
				'placeholder' => $placeholder,
				'autocomplete' => 'off',
				'maxlength' => SearchSetting::QUERY_MAX_LENGTH,
			]);

		$h .= $form->close();

		return $h;

	}

}
?>
