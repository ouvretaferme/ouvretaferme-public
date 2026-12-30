<?php
namespace main;

/**
 * La tête d'un écran de structure ou de groupe (`DesignUi::getMasthead()`), qui n'est pas la bande d'un
 * réseau ou d'une AMAP (`DesignUi::getPageMasthead()`), et leurs gestes : regroupés en barre dans la
 * bande et dans la tête d'un groupe, gardés dans celle d'un écran de structure (`withGestures: FALSE`).
 *
 * Les gestes se retrouvent en lisant le texte exact que `getPageHeader()` rend autour d'eux : la
 * boîte `util-page-header-aside`, puis un commentaire par emplacement. Une classe ajoutée à la boîte
 * ou un emplacement renommé ferait échouer cette lecture sans aucune erreur, et les gestes resteraient
 * dans la tête au lieu de passer dans la barre. Le test fixe donc l'arbre rendu.
 *
 * Le contexte tient dans la même case que son titre dès que la tête porte des gestes : au téléphone, un
 * geste qui passe à la ligne se poserait sinon entre les deux. Une tête à retour nommé range elle-même ses
 * morceaux et ne reçoit pas cette case, qui la romprait.
 *
 * Lancement : dev/test package=main file=PageMasthead
 */
class PageMastheadTest extends \Test {

	const string TITLE = 'Collecte de mars';
	const string CONTEXT = 'Exercice 2026';
	const string LOGO = '<img src="logo.png"/>';
	const string TOOLS = '<a class="btn btn-outline-secondary tools-gesture">Envoyer</a>';
	const string CREATE = '<a class="btn btn-secondary create-gesture">Terminer</a>';
	const string SETTINGS = '<a class="btn btn-outline-secondary settings-gesture">Réglages</a>';

	private function parseMasthead(string $html): \Dom\Element {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR)->body->firstElementChild;
	}

	public function testGesturesLeaveTheHeader(): void {

		$masthead = $this->parseMasthead(DesignUi::getPageMasthead(DesignUi::getPageHeader(self::TITLE, tools: self::TOOLS, create: self::CREATE, settings: self::SETTINGS)));

		$this->assertEquals(0, $masthead->querySelectorAll('.util-page-header .util-page-header-aside')->length, 'la tête garde ses gestes, la bande n\'a pas reconnu la boîte que rend getPageHeader()');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-actions > .util-masthead-bar')->length, 'les outils et la roue ne passent pas dans la barre');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-bar > .tools-gesture')->length, 'les outils ne sont pas dans la barre');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-bar > .settings-gesture')->length, 'la roue n\'est pas dans la barre');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-actions > .util-masthead-bar + .create-gesture')->length, 'la création ne suit pas la barre');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-page-header h1')->length, 'le titre ne reste pas dans la tête');

	}

	public function testCreateAloneHasNoBar(): void {

		$masthead = $this->parseMasthead(DesignUi::getPageMasthead(DesignUi::getPageHeader(self::TITLE, create: self::CREATE)));

		$this->assertEquals(0, $masthead->querySelectorAll('.util-page-header .util-page-header-aside')->length, 'la tête garde la création');
		$this->assertEquals(0, $masthead->querySelectorAll('.util-masthead-bar')->length, 'une barre s\'ouvre sans outil ni roue');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-actions > .create-gesture')->length, 'la création n\'est pas dans la boîte des gestes');

	}

	public function testGesturesStayInTheHeader(): void {

		$masthead = $this->parseMasthead(DesignUi::getMasthead(DesignUi::getPageHeader(self::TITLE, tools: self::TOOLS, create: self::CREATE, settings: self::SETTINGS), withGestures: FALSE));

		$this->assertEquals(1, $masthead->querySelectorAll('.util-page-header > .util-page-header-aside')->length, 'la tête ne garde pas ses gestes');
		$this->assertEquals(3, $masthead->querySelectorAll('.util-page-header-aside > .btn')->length, 'les trois gestes ne restent pas dans la boîte de la tête');
		$this->assertEquals(0, $masthead->querySelectorAll('.util-masthead-actions')->length, 'la tête ouvre une boîte de gestes à côté d\'elle');
		$this->assertEquals(0, $masthead->querySelectorAll('.util-masthead-bar')->length, 'la tête soude les outils et la roue');

	}

	public function testElementGathersGestures(): void {

		$masthead = $this->parseMasthead(DesignUi::getMasthead(DesignUi::getPageHeader(self::TITLE, tools: self::TOOLS, create: self::CREATE, settings: self::SETTINGS)));

		$this->assertEquals(0, $masthead->querySelectorAll('.util-page-header .util-page-header-aside')->length, 'la tête d\'un groupe garde ses gestes');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-actions > .util-masthead-bar > .tools-gesture + .settings-gesture')->length, 'les outils et la roue ne passent pas dans la barre');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-actions > .util-masthead-bar + .create-gesture')->length, 'la création ne suit pas la barre');

	}

	public function testFiguresFollowTheTitleBesideGestures(): void {

		$figures = '<div class="own-figures"><div>30,00 €</div></div>';

		// Les chiffres passent sous le titre avant que les gestes ne quittent sa ligne : ils partagent donc la bande du
		// titre, et les gestes restent à côté d'elle.
		foreach([
			'sans contexte' => DesignUi::getPageHeader(self::TITLE, tools: self::TOOLS, create: self::CREATE),
			'à contexte' => DesignUi::getPageHeader(self::TITLE, context: 'Exercice 2026', tools: self::TOOLS, create: self::CREATE),
			'à logo' => DesignUi::getPageHeader(self::TITLE, logo: '<img src="logo.png"/>', tools: self::TOOLS, create: self::CREATE),
			'à retour nommé' => DesignUi::getPageHeader(self::TITLE, back: '/retour', tools: self::TOOLS, create: self::CREATE, backLabel: 'Aides'),
		] as $case => $header) {

			$masthead = $this->parseMasthead(DesignUi::getPageMasthead($header, 'house-fill', figures: $figures));

			$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-head > .util-page-band > .util-page-header + .util-masthead-figures > .own-figures')->length, 'dans une tête '.$case.', les chiffres ne suivent pas le titre dans sa bande');
			$this->assertEquals(1, $masthead->querySelectorAll('.own-figures')->length, 'une tête '.$case.' pose deux fois ses chiffres');
			$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-head > .util-page-band + .util-masthead-actions:last-child .create-gesture')->length, 'dans une tête '.$case.', les gestes ne ferment pas la rangée');

		}

	}

	public function testFiguresCloseARowWithoutGestures(): void {

		$figures = '<div class="own-figures"><div>30,00 €</div></div>';
		$masthead = $this->parseMasthead(DesignUi::getPageMasthead(DesignUi::getPageHeader(self::TITLE, context: 'Exercice 2026'), figures: $figures));

		$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead-head > .util-page-band + .util-masthead-figures:last-child > .own-figures')->length, 'sans geste, les chiffres ne se posent plus à côté de la bande');

	}

	public function testElementIsNotTheBand(): void {

		$masthead = $this->parseMasthead(DesignUi::getMasthead(DesignUi::getPageHeader(self::TITLE)));

		$this->assertEquals(0, $masthead->querySelectorAll('.util-page-hero')->length + ($masthead->classList->contains('util-page-hero') ? 1 : 0), 'la tête d\'un écran de structure porte la bande des pages publiques');
		$this->assertTrue($masthead->classList->contains('util-masthead'), 'la tête n\'est pas util-masthead');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-masthead > .container > .util-masthead-head > .util-page-band')->length, 'la tête ne pose pas son contenu dans son .container');
		$this->assertEquals(0, $masthead->querySelectorAll('.container .container')->length, 'la tête imbrique deux .container');
		$this->assertEquals(0, $masthead->querySelectorAll('.util-masthead-thumb')->length, 'la tête pose une vignette');

	}

	public function testElementCarriesClassAndStyle(): void {

		$masthead = $this->parseMasthead(DesignUi::getMasthead(DesignUi::getPageHeader(self::TITLE), class: 'structure-template-main-title util-masthead-community util-masthead-bordered', style: ' style="--community: #123456"'));

		$this->assertEquals('util-masthead structure-template-main-title util-masthead-community util-masthead-bordered', $masthead->getAttribute('class'), 'la classe du nœud ne se pose pas sur la tête');
		$this->assertEquals('--community: #123456', $masthead->getAttribute('style'), 'le style du nœud ne se pose pas sur la tête');

	}

	public function testBackWithoutUrlIsAButton(): void {

		$button = $this->parseMasthead(DesignUi::getMasthead(DesignUi::getPageHeader(self::TITLE, back: NULL)));

		$this->assertEquals(1, $button->querySelectorAll('button[type="button"][onclick="history.back();"].util-page-header-back')->length, 'le retour par l\'historique n\'est pas un bouton, Tab ne l\'atteint pas');
		$this->assertEquals(0, $button->querySelectorAll('a.util-page-header-back')->length, 'le retour par l\'historique reste un lien sans adresse');

		$link = $this->parseMasthead(DesignUi::getMasthead(DesignUi::getPageHeader(self::TITLE, back: '/retour')));

		$this->assertEquals(1, $link->querySelectorAll('a[href="/retour"].util-page-header-back')->length, 'un retour qui a une adresse n\'est plus un lien');

	}

	public function testKickerFollowsTheNamedBack(): void {

		foreach(['a' => '/retour', 'button' => NULL] as $tag => $back) {

			$masthead = $this->parseMasthead(DesignUi::getMasthead(DesignUi::getPageHeader(self::TITLE, back: $back, backLabel: 'Aides', kicker: 'Subvention')));

			$this->assertEquals(1, $masthead->querySelectorAll('.util-page-header-main > '.$tag.'.util-page-header-back + .util-page-header-kicker + h1')->length, 'la ligne au-dessus du titre ne suit pas un retour nommé en '.$tag);

		}

	}

	public function testContextStaysWithItsTitle(): void {

		$header = $this->parseMasthead(DesignUi::getPageHeader(self::TITLE, context: self::CONTEXT, back: '/retour', tools: self::TOOLS, create: self::CREATE));

		$this->assertEquals(1, $header->querySelectorAll('.util-page-header > .util-page-header-lead > .util-page-header-main + .util-page-header-context')->length, 'le contexte n\'est pas dans la case de son titre, après lui');
		$this->assertEquals(1, $header->querySelectorAll('.util-page-header > .util-page-header-lead + .util-page-header-aside')->length, 'les gestes ne suivent pas la case du titre et de son contexte');

		$masthead = $this->parseMasthead(DesignUi::getMasthead(DesignUi::getPageHeader(self::TITLE, context: self::CONTEXT, back: '/retour', tools: self::TOOLS, create: self::CREATE)));

		$this->assertEquals(1, $masthead->querySelectorAll('.util-page-header-lead > .util-page-header-main + .util-page-header-context')->length, 'la tête d\'un groupe sépare le contexte de son titre');
		$this->assertEquals(1, $masthead->querySelectorAll('.util-page-band + .util-masthead-actions > .util-masthead-bar + .create-gesture')->length, 'les gestes d\'un groupe ne sortent plus de la tête quand elle porte un contexte');

	}

	public function testNamedBackPlacesItsOwnContext(): void {

		foreach([TRUE, FALSE] as $withGestures) {

			$masthead = $this->parseMasthead(DesignUi::getMasthead(DesignUi::getPageHeader(self::TITLE, context: self::CONTEXT, back: '/retour', tools: self::TOOLS, backLabel: 'Aides'), withGestures: $withGestures));

			$this->assertEquals(1, $masthead->querySelectorAll('.util-page-band > .util-page-header > .util-page-header-main + .util-page-header-context')->length, 'sous un retour nommé, une case s\'intercale entre la tête et son titre, gestes '.($withGestures ? 'sortis' : 'gardés'));
			$this->assertEquals(1, $masthead->querySelectorAll($withGestures ? '.util-masthead-head > .util-page-band + .util-masthead-actions .tools-gesture' : '.util-page-header > .util-page-header-context + .util-page-header-aside > .tools-gesture')->length, 'sous un retour nommé, les gestes '.($withGestures ? 'sortis ne suivent pas la bande' : 'gardés ne suivent pas le contexte dans la tête'));

		}

	}

	public function testHeaderWithoutContextOrGesturesKeepsItsTree(): void {

		foreach([
			'sans contexte' => DesignUi::getPageHeader(self::TITLE, tools: self::TOOLS),
			'sans geste' => DesignUi::getPageHeader(self::TITLE, context: self::CONTEXT),
			'à logo' => DesignUi::getPageHeader(self::TITLE, context: self::CONTEXT, logo: self::LOGO, tools: self::TOOLS),
		] as $case => $html) {
			$this->assertEquals(1, $this->parseMasthead($html)->querySelectorAll('.util-page-header > .util-page-header-main')->length, 'le titre d\'une tête '.$case.' n\'est plus posé dans la tête elle-même');
		}

	}

	/** La boîte d'une tête et la barre qu'en tire `pullGesturesBar()`, la première dans l'ordre du document. */
	private function parsePulled(string $header): array {

		[$bare, $bar] = DesignUi::pullGesturesBar($header);

		return [$bare, $bar, \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$bar.'</body></html>', LIBXML_NOERROR)->body];

	}

	public function testPulledGesturesLeaveAHeaderWithoutThem(): void {

		$gestures = ['tools' => self::TOOLS, 'create' => self::CREATE, 'settings' => self::SETTINGS, 'search' => '<div class="own-search"></div>'];

		// La tête rendue est celle d'un écran qui n'a jamais eu ces gestes, à l'octet : un reste de boîte, de commentaire
		// ou de case lui garderait la mise en page d'une tête à gestes.
		foreach([
			'sans contexte' => [],
			'à contexte' => ['context' => self::CONTEXT],
			'à logo' => ['logo' => self::LOGO, 'context' => self::CONTEXT],
			'à retour nommé' => ['back' => '/retour', 'backLabel' => 'Aides', 'context' => self::CONTEXT],
			'à ligne au-dessus' => ['kicker' => '<span>Contrat</span>', 'context' => self::CONTEXT],
			'à saison et pages voisines' => ['season' => '<a>Saison 2026</a>', 'pages' => '<div class="own-pages"></div>', 'state' => '<span>Brouillon</span>'],
		] as $case => $arguments) {

			foreach([
				'tous ses gestes' => $gestures,
				'la recherche seule' => ['search' => $gestures['search']],
				'la création seule' => ['create' => self::CREATE],
			] as $kept => $given) {

				[$bare, $bar] = DesignUi::pullGesturesBar(DesignUi::getPageHeader(self::TITLE, ...$arguments, ...$given));

				$this->assertEquals(DesignUi::getPageHeader(self::TITLE, ...$arguments), $bare, 'une tête '.$case.' qui portait '.$kept.' n\'est pas celle d\'un écran qui n\'en a pas');
				$this->assertTrue($bar !== '', 'une tête '.$case.' perd '.$kept);

			}

		}

	}

	public function testPulledBarKeepsTheOrder(): void {

		$help = '<span class="util-help own-help">?</span>';

		[, , $body] = $this->parsePulled(DesignUi::getPageHeader(self::TITLE, tools: self::TOOLS, create: self::CREATE, settings: self::SETTINGS.$help, search: '<div class="own-search"></div>'));

		$order = [];

		foreach($body->querySelectorAll('.util-page-gestures > .util-gestures-bar :is(.create-gesture, .tools-gesture, .own-search, .settings-gesture, .own-help)') as $gesture) {
			$order[] = array_first(array_intersect(iterator_to_array($gesture->classList), ['create-gesture', 'tools-gesture', 'own-search', 'settings-gesture', 'own-help']));
		}

		$this->assertEquals(['create-gesture', 'tools-gesture', 'own-search', 'settings-gesture', 'own-help'], $order, 'la barre ne suit pas l\'ordre création, outils, recherche, roue et aide');
		$this->assertEquals(1, $body->querySelectorAll('.util-gestures-bar-start > .create-gesture')->length, 'la création n\'ouvre pas la barre au bord gauche');

	}

	public function testHeaderWithoutGesturesHasNoBar(): void {

		$header = DesignUi::getPageHeader(self::TITLE, context: self::CONTEXT, season: '<a>Saison 2026</a>');

		$this->assertEquals([$header, ''], DesignUi::pullGesturesBar($header), 'une tête sans geste ni recherche ouvre une barre vide');

		// Une seconde lecture ne trouve plus rien : la barre ne se pose pas deux fois.
		[$bare] = DesignUi::pullGesturesBar(DesignUi::getPageHeader(self::TITLE, create: self::CREATE));

		$this->assertEquals([$bare, ''], DesignUi::pullGesturesBar($bare), 'la tête dont les gestes sont sortis rend une seconde barre');

	}

	public function testRedrawnHeaderKeepsItsGestures(): void {

		// Une action remplace cette tête par son id : ses gestes, sortis d'elle, ne seraient plus redessinés avec elle.
		$header = '<div id="own-header">'.DesignUi::getPageHeader(self::TITLE, create: self::CREATE, search: '<div class="own-search"></div>').'</div>';

		$this->assertEquals([$header, ''], DesignUi::pullGesturesBar($header), 'une tête qu\'une action redessine perd ses gestes');

	}

	/**
	 * PCRE s'arrête sur une tête trop grande pour ses limites et rend NULL. La tête reste alors entière, gestes et
	 * recherche compris, sous l'écran d'une structure comme sous celui d'un groupe : l'écran lèverait sinon une erreur.
	 */
	public function testAHeaderBeyondPcreStaysWhole(): void {

		$gestures = ['tools' => self::TOOLS.str_repeat('<i></i>', 2000), 'create' => self::CREATE];
		$pull = DesignUi::pullGesturesBar(...);
		$group = new \ReflectionMethod(DesignUi::class, 'getMastheadGestures')->getClosure();

		foreach([
			'tête à gestes' => [DesignUi::getPageHeader(self::TITLE, ...$gestures), $pull],
			'tête à recherche seule' => [DesignUi::getPageHeader(self::TITLE, search: '<div class="own-search">'.str_repeat('<i></i>', 2000).'</div>'), $pull],
			'tête à gestes et à grande recherche' => [DesignUi::getPageHeader(self::TITLE, create: self::CREATE, search: '<div class="own-search">'.str_repeat('<i></i>', 2000).'</div>'), $pull],
			'tête d\'un groupe' => [DesignUi::getPageHeader(self::TITLE, ...$gestures), $group],
		] as $case => [$header, $extract]) {

			$this->assertTrue($extract($header)[1] !== '', 'sous les limites ordinaires, la '.$case.' garde ses gestes, le cas n\'éprouve plus rien');
			$this->assertEquals([$header, ''], $this->withPcreLimit(fn() => $extract($header)), 'au-delà des limites, la '.$case.' n\'est plus entière');

		}

	}

	private function withPcreLimit(\Closure $callback): mixed {

		$jit = ini_set('pcre.jit', '0');
		$limit = ini_set('pcre.backtrack_limit', '1000');

		try {
			return $callback();
		} finally {
			ini_set('pcre.jit', $jit);
			ini_set('pcre.backtrack_limit', $limit);
		}

	}

	public function testHeaderWithoutGestures(): void {

		$masthead = $this->parseMasthead(DesignUi::getPageMasthead(DesignUi::getPageHeader(self::TITLE)));

		$this->assertEquals(0, $masthead->querySelectorAll('.util-masthead-actions')->length, 'une boîte de gestes s\'ouvre sans geste');

	}

}
?>
