<?php
namespace structure;

/**
 * La place de l'astuce d'un écran de structure (`$data->tip`) : sous la barre de boutons quand la vue la pose, que la
 * barre ouvre le contenu ou suive les onglets de l'écran, et en tête du contenu sinon. Elle se glissait entre le titre
 * et la barre, et au-dessus des onglets, qui ne montaient plus dans la tête.
 *
 * L'écran se bâtit par `StructureTemplate::build()`, le chemin de toute vue, sur la structure F1 du décor. Seul le corps
 * de la page se lit : la navigation n'y change rien. Le passage d'un écran à l'autre sans recharger et « Masquer » se
 * jugent dans Chrome. Aucune écriture en base.
 *
 * Lancement : dev/test package=structure file=TemplateTip
 */
class TemplateTipTest extends \Test {

	const TIP = 'sequence-weeks';

	const CONTENT = '<div class="own-list"></div>';

	const BOXES = [
		'util-page-gestures' => 'barre',
		'tabs-page-head' => 'rangée d\'onglets',
		'tabs-page' => 'onglets',
		'own-list' => 'liste',
	];

	private Structure $eStructure;

	public function init() {

		$this->eStructure = Structure::model()
			->select(Structure::getSelection())
			->whereId(FixtureLib::F1)
			->get();

		Structure::setConnected($this->eStructure);

	}

	/** Le corps de l'écran que rend cette vue, avec cette astuce ou aucune : son container, qui suit la tête. */
	private function buildContent(\Closure $view, ?string $tip = self::TIP): \Dom\Element {

		$template = new class extends \StructureTemplate {

			protected function buildHtml(string $stream): string {
				return $this->getMain($stream);
			}

		};

		$data = new \stdClass();
		$data->eStructure = $this->eStructure;
		$data->tip = $tip;

		$template->setData($data);

		$h = $template->build(fn() => $view($template));

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$h.'</body></html>', LIBXML_NOERROR);

		return $document->querySelector('body > .structure-template-main-container');

	}

	/** Ce que porte une boîte, dans l'ordre, par le nom de chaque enfant. */
	private function getChildren(\Dom\Element $box): array {

		$children = [];

		foreach($box->children as $child) {

			if($child->id === 'tip-'.self::TIP) {
				$children[] = 'astuce';
				continue;
			}

			$name = NULL;

			foreach(self::BOXES as $class => $label) {
				if($child->classList->contains($class)) {
					$name = $label;
				}
			}

			$children[] = $name ?? $child->nodeName.'.'.$child->className;

		}

		return $children;

	}

	private function getHeader(): string {
		return \main\DesignUi::getPageHeader('Titre', create: '<a class="btn">Créer</a>');
	}

	public function testTipFollowsTheBarOfTheContent(): void {

		$content = $this->buildContent(function(\StructureTemplate $t) {
			$t->mainTitle = $this->getHeader();
			echo $t->pullGesturesBar();
			echo self::CONTENT;
		});

		$this->assertEquals(['barre', 'astuce', 'liste'], $this->getChildren($content), 'l\'astuce ne suit pas la barre qui ouvre le contenu');

	}

	public function testTipFollowsTheBarUnderTheTabs(): void {

		$content = $this->buildContent(function(\StructureTemplate $t) {
			$t->mainTitle = $this->getHeader();
			echo \main\DesignUi::getPageTabs('<a class="tab-item selected">Liste</a>', panels: $t->pullGesturesBar());
			echo self::CONTENT;
		});

		// Les onglets ne montent dans la tête que s'ils ouvrent le contenu
		$this->assertEquals(['onglets', 'liste'], $this->getChildren($content), 'les onglets n\'ouvrent pas le contenu, ou l\'astuce en est sortie');
		$this->assertEquals(['rangée d\'onglets', 'barre', 'astuce'], $this->getChildren($content->firstElementChild), 'l\'astuce ne suit pas la barre posée sous les onglets');

	}

	/** Les autres écrans gardent l'astuce en tête du contenu, la barre qu'une vue demande pour une tête sans geste étant vide. */
	public function testTipOpensAContentWithoutBar(): void {

		$content = $this->buildContent(function(\StructureTemplate $t) {
			$t->mainTitle = $this->getHeader();
			echo self::CONTENT;
		});

		$this->assertEquals(['astuce', 'liste'], $this->getChildren($content), 'un écran qui ne sort pas ses gestes perd la place de son astuce');

		$content = $this->buildContent(function(\StructureTemplate $t) {
			$t->mainTitle = \main\DesignUi::getPageHeader('Titre');
			echo \main\DesignUi::getPageTabs('<a class="tab-item selected">Liste</a>', panels: $t->pullGesturesBar());
			echo self::CONTENT;
		});

		// Sous des onglets, une astuce rendue sans barre se verrait dans leur boîte ; en tête du contenu, rien ne la distinguerait
		$this->assertEquals(['astuce', 'onglets', 'liste'], $this->getChildren($content), 'une tête sans geste laisse l\'astuce descendre sous les onglets');

	}

	public function testScreenWithoutTipKeepsItsBar(): void {

		$content = $this->buildContent(function(\StructureTemplate $t) {
			$t->mainTitle = $this->getHeader();
			echo $t->pullGesturesBar();
			echo self::CONTENT;
		}, tip: NULL);

		$this->assertEquals(['barre', 'liste'], $this->getChildren($content), 'un écran sans astuce pose autre chose que sa barre et son contenu');

	}

}
?>
