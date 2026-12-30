<?php
namespace toolbox;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * L'accueil des outils selon le nombre de pluviomètres et de compteurs et selon la largeur, puis les gestes de ses saisies :
 * une ligne touchée déplie la sienne, et ce qui est tapé ailleurs survit à un ajout, qui recharge la page.
 *
 * Le test lit la base et n'y écrit rien : la structure est fictive, ses outils et ses lieux sont faits à la main, et le HTML
 * de la page tourne sous node avec ses scripts. Ce que chaque ligne dit et enregistre est à `PhoneTools`. La mise en page se
 * juge dans Chrome.
 *
 * Lancement : dev/test package=toolbox file=PhoneToolsEntry
 */
class PhoneToolsEntryTest extends \Test {

	use \main\PhoneFixture;
	use \util\ScreenNodeFixture;

	const STRUCTURE = PHP_INT_MAX;

	const GAUGES = [1 => 'La ferme', 2 => 'Parcelle zz Serre', 3 => 'Parcelle zz Grand champ'];
	const WATER_METERS = [1 => 'zz Forage', 2 => 'zz Réseau', 3 => 'zz Puits'];

	private \structure\Structure $eStructure;
	private \user\User $eUserInitial;
	private array $cMemberOnlineInitial;

	public function setUp(): void {

		$this->setClock('2026-10-02 10:00:00');

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();

		$this->eStructure = new \structure\Structure(['id' => self::STRUCTURE, 'type' => \structure\Structure::PRODUCER, 'producerType' => NULL]);
		$this->eStructure->conf(\structure\Feature::class)['hasToolbox'] = [ToolboxSetting::TOOL_RAIN, ToolboxSetting::TOOL_WATER];

		$eUser = new \user\User(['id' => PHP_INT_MAX]);
		\user\ConnectionLib::setOnline($eUser);

		self::getMemberCache()->setValue(NULL, [$eUser['id'] => new \Collection([
			self::STRUCTURE => new \structure\Member([
				'structure' => self::STRUCTURE,
				'role' => new \structure\Role(['admin' => FALSE, 'planning' => \structure\Role::FULL, 'productionObserve' => TRUE]),
			]),
		])]);

	}

	public function tearDown(): void {
		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);
	}

	/** Un seul lieu se relève sur la carte même, sans être nommé ; dès deux, chacun a sa ligne et sa saisie. */
	public function testEachPlaceHasItsLineFromTwo(): void {

		$getPlaces = function(int $gauges, int $waterMeters): array {

			$document = $this->getPhoneDocument($this->getList($gauges, $waterMeters));

			return [$this->getNames($document), $this->getForms($document)];

		};

		$this->assertEquals([[], ['rain-quick-1', 'water-quick-1']], $getPlaces(1, 1), 'un pluviomètre et un compteur');

		foreach([2, 3] as $count) {

			$gauges = array_slice(self::GAUGES, 0, $count, TRUE);
			$waterMeters = array_slice(self::WATER_METERS, 0, $count, TRUE);

			$this->assertEquals([array_values($gauges), [...$this->getIds('rain-quick-', $gauges), 'water-quick-1']], $getPlaces($count, 1), $count.' pluviomètres');
			$this->assertEquals([array_values($waterMeters), ['rain-quick-1', ...$this->getIds('water-quick-', $waterMeters)]], $getPlaces(1, $count), $count.' compteurs');

		}

	}

	/** Au bureau, la carte de l'eau additionne ses compteurs, sans les nommer ni les relever. */
	public function testTheDesktopNamesTheGaugesOnly(): void {

		$html = $this->getList(3, 3);

		$this->assertEquals([...array_values(self::GAUGES), ...array_values(self::WATER_METERS)], $this->getNames($this->getPhoneDocument($html)), 'le téléphone nomme chaque lieu');

		$document = $this->getDesktopDocument($html);

		$this->assertEquals(array_values(self::GAUGES), $this->getNames($document), 'le bureau ne nomme que les pluviomètres');
		$this->assertEquals([], $this->getForms($document), 'et n\'a pas de saisie dans la page, le + ouvrant la sienne');

	}

	/** L'étoile quitte la carte au téléphone sans que l'outil perde son geste : la roue de sa page le porte. */
	public function testTheStarLeavesTheCardForTheMenu(): void {

		$html = $this->getList(1, 1);

		$this->assertEquals([ToolboxSetting::TOOL_RAIN, ToolboxSetting::TOOL_WATER], array_keys($this->getStars($this->getDesktopDocument($html))), 'au bureau, chaque outil utilisé a son étoile');
		$this->assertEquals([], $this->getStars($this->getPhoneDocument($html)), 'au téléphone, aucun');

		foreach([[[], 'Ajouter au menu'], [[ToolboxSetting::TOOL_RAIN], 'Retirer du menu']] as [$toolsFavorite, $label]) {

			$html = new ToolUi()->getHeader($this->eStructure, ToolboxSetting::TOOL_RAIN, $toolsFavorite, '');

			$this->assertEquals([ToolboxSetting::TOOL_RAIN => $label], $this->getStars($this->getPhoneDocument($html)), 'au téléphone, le menu de l\'outil propose « '.$label.' »');

		}

	}

	/** Une ligne touchée referme la précédente, sauf celle où une quantité attend encore d'être ajoutée. */
	public function testATouchedLineUnfoldsItsEntry(): void {

		$html = $this->getList(3, 1);

		$steps = $this->playScreen(['production/toolbox/static/js/tool.js'], ['page' => $html], [], '
			let focused = null;
			Element.prototype.focus = function() { focused = [this.closest("form").id, this.name]; };

			const getRow = i => get("#rain-quick-"+ i).closest(".util-table-row");
			const touch = i => click(getRow(i).querySelector("[type=\"button\"]"));
			const steps = [];
			const note = () => steps.push([[1, 2, 3].map(i => getRow(i).className), focused]);

			open(screens.page);
			note();
			touch(1);
			note();
			touch(2);
			note();
			type(getRow(2).querySelector("[name=\"rain\"]"), "12");
			touch(3);
			note();
			touch(3);
			note();

			return steps;
		');

		if($this->assertDecorPresent($steps !== NULL, 'les cinq états de l\'écran, joués sous node') === FALSE) {
			return;
		}

		$this->assertEquals([
			'la page ouverte' => [[], NULL],
			'la première touchée' => [['rain-quick-1'], ['rain-quick-1', 'rain']],
			'la deuxième, rien n\'étant tapé dans la première' => [['rain-quick-2'], ['rain-quick-2', 'rain']],
			'la troisième, 12 mm étant tapés dans la deuxième' => [['rain-quick-2', 'rain-quick-3'], ['rain-quick-3', 'rain']],
			'la troisième touchée de nouveau' => [['rain-quick-2'], ['rain-quick-3', 'rain']],
		], array_combine([
			'la page ouverte',
			'la première touchée',
			'la deuxième, rien n\'étant tapé dans la première',
			'la troisième, 12 mm étant tapés dans la deuxième',
			'la troisième touchée de nouveau',
		], array_map(fn(array $step) => [$this->getUnfolded($html, $step[0]), $step[1]], $steps)), 'les saisies à l\'écran, puis le champ où le curseur se place');

	}

	/**
	 * Ce qui est tapé pour un autre lieu revient avec sa ligne dépliée, ce qui vient d'être ajouté non. La page rechargée est
	 * celle du lendemain : une date que personne n'a changée est la sienne.
	 */
	public function testWhatIsTypedOutlivesAnAddition(): void {

		$html = $this->getList(3, 1);
		$this->setClock('2026-10-03 00:01:00');
		$htmlAfter = $this->getList(3, 1);

		$fw = new \FailWatch();
		\Fail::log('Rain::rain.check');

		$play = fn(string $gesture): ?array => $this->playScreen(['production/toolbox/static/js/tool.js'], ['page' => $html, 'after' => $htmlAfter], [
			'added' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->ajaxReload()),
			'refused' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->js()->errors($fw)),
			'reloaded' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#toolbox-list')->outerHtml($htmlAfter)),
		], '
			// Ce que le rechargement demande à lime.js et que le décor n\'a pas
			context.Lime.Alert.hideStaticErrors = () => {};
			Object.assign(context.Lime.History, {saveScroll: () => {}, purgeLayers: () => Promise.resolve()});
			context.Lime.Panel = {purge: () => {}};
			document.body.dataset.context = "/";

			const getForm = id => get("#"+ id);
			const getState = () => ["rain-quick-1", "rain-quick-2", "rain-quick-3", "water-quick-1"].map(id => {
				const form = getForm(id);
				return [form.elements.date.value, form.querySelector("[type=\"number\"]").value, form.closest(".util-table-row")?.className ?? null];
			});
			const add = id => run(getForm(id), `new Ajax.Query(this).trigger(this.qs("[type=submit]")).url(this.getAttribute("data-ajax-form")).body(this.form()).fetch()`);

			open(screens.page);
			[["rain-quick-1", "4.5"], ["rain-quick-2", "12"]].forEach(([id, rain]) => {
				click(getForm(id).closest(".util-table-row").querySelector("[type=\"button\"]"));
				type(getForm(id).elements.rain, rain);
			});
			type(getForm("rain-quick-1").elements.date, "2026-09-28");
			type(getForm("water-quick-1").elements.value, "320");
			'.$gesture.'
			return getState();
		');

		$getState = function(?array $state) use($html): array {

			$unfolded = $this->getUnfolded($html, array_slice(array_column($state ?? [], 2), 0, 3));

			return array_map(fn(array $entry, string $id) => [$entry[0], $entry[1], in_array($id, $unfolded, TRUE)], $state ?? [], array_slice(['rain-quick-1', 'rain-quick-2', 'rain-quick-3', 'water-quick-1'], 0, count($state ?? [])));

		};

		$this->assertEquals([
			['2026-09-28', '4.5', TRUE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '320', FALSE],
		], $getState($play('
			add("rain-quick-2");
			await answer(0, answers.added);
			await answer(1, answers.reloaded);
		')), 'l\'ajout de la deuxième ligne garde la première et le compteur');

		$this->assertEquals([
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '320', FALSE],
		], $getState($play('
			add("rain-quick-2");
			await answer(0, answers.added);
			add("rain-quick-1");
			await answer(1, answers.reloaded);
			await answer(2, answers.added);
			await answer(3, answers.reloaded);
		')), 'la première, ajoutée pendant que la page se recharge, ne revient pas');

		$this->assertEquals([
			['2026-09-28', '7', TRUE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '320', FALSE],
		], $getState($play('
			add("rain-quick-2");
			await answer(0, answers.added);
			add("rain-quick-1");
			await answer(1, answers.reloaded);
			type(getForm("rain-quick-1").elements.rain, "7");
			try {
				add("rain-quick-1");
			} catch(error) {
				if(error !== "LOCK_FAILED") {
					throw error;
				}
			}
			await answer(2, answers.added);
			await answer(3, answers.reloaded);
		')), 'une autre quantité, touchée avant la réponse de la première, reste à l\'écran');

		$this->assertEquals(['12', NULL, '4.5'], $play('
			add("rain-quick-2");
			await answer(0, answers.added);
			add("rain-quick-1");
			await answer(1, answers.reloaded);
			try {
				add("rain-quick-1");
			} catch(error) {
				if(error !== "LOCK_FAILED") {
					throw error;
				}
			}
			return requests.map(({body}) => body?.get("rain") ?? null);
		'), 'et, touchée de nouveau avant sa réponse, elle ne part pas une seconde fois');

		$this->assertEquals([
			['2026-09-28', '4.5', TRUE],
			['2026-10-03', '12', TRUE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
		], $getState($play('
			add("rain-quick-1");
			add("rain-quick-2");
			await answer(1, answers.refused);
			await answer(0, answers.refused);
			add("water-quick-1");
			await answer(2, answers.added);
			await answer(3, answers.reloaded);
		')), 'deux refus ne perdent rien, et l\'ajout au compteur garde les deux lignes de pluie');

		$this->assertEquals([
			['2026-09-28', '4.5', TRUE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
		], $getState($play('
			add("rain-quick-1");
			add("rain-quick-2");
			await answer(1, answers.added);
			await answer(2, answers.reloaded);
			await answer(0, answers.refused);
			add("water-quick-1");
			await answer(3, answers.added);
			await answer(4, answers.reloaded);
		')), 'la première, refusée après le rechargement que la deuxième a demandé, garde sa saisie');

		$this->assertEquals([
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
			['2026-10-03', '', FALSE],
		], $getState($play('
			document.dispatchEvent(new CustomEvent("navigation.sleep"));
			open(screens.after);
		')), 'la page quittée puis rouverte repart vide');

	}

	/** Les lieux que ce document nomme, dans son ordre. */
	private function getNames(\Dom\HTMLDocument $document): array {

		$text = $this->getPhoneText($document->body);

		$positions = array_filter(array_map(fn(string $name) => mb_strpos($text, $name), array_combine([...self::GAUGES, ...self::WATER_METERS], [...self::GAUGES, ...self::WATER_METERS])), fn(int|false $position) => $position !== FALSE);
		asort($positions);

		return array_keys($positions);

	}

	private function getForms(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $form) => $form->id, iterator_to_array($document->querySelectorAll('form')));
	}

	private function getIds(string $prefix, array $places): array {
		return array_map(fn(int $id) => $prefix.$id, array_keys($places));
	}

	/** Les étoiles d'un document, chacune par son outil et le mot qu'elle montre. */
	private function getStars(\Dom\HTMLDocument $document): array {

		$stars = [];

		foreach($document->querySelectorAll('[data-ajax="/toolbox/favorite:doToggle"]') as $star) {
			$stars[$star->getAttribute('post-tool')] = $this->getPhoneText($star);
		}

		return $stars;

	}

	/**
	 * Les saisies de pluie à l'écran quand leurs lignes, dans l'ordre, portent ces classes : ce que la feuille du socle cache
	 * dans un pli fermé est retiré.
	 */
	private function getUnfolded(string $html, array $classes): array {

		$document = $this->getPhoneDocument($html);

		foreach($classes as $position => $class) {
			$document->getElementById('rain-quick-'.($position + 1))->closest('.util-table-row')->setAttribute('class', $class);
		}

		foreach(\dev\CssLib::parse(file_get_contents(LIME_DIRECTORY.'/main/main/static/css/component.css')) as $rule) {

			if($rule['property'] !== 'display' or $rule['value'] !== 'none' or $rule['media'] !== '' or str_contains($rule['selector'], '.util-fold-content') === FALSE) {
				continue;
			}

			foreach($document->querySelectorAll($rule['selector']) as $node) {
				$node->remove();
			}

		}

		return array_values(array_filter($this->getForms($document), fn(string $id) => str_starts_with($id, 'rain-quick-')));

	}

	/** La page de cette structure, avec les premiers pluviomètres et les premiers compteurs, tous relevés. */
	private function getList(int $gauges, int $waterMeters): string {

		$cGauge = new \Collection();

		foreach(array_slice(self::GAUGES, 0, $gauges, TRUE) as $id => $name) {
			$cGauge[$id] = new Gauge([
				'id' => $id, 'structure' => $this->eStructure, 'status' => Gauge::ACTIVE,
				'zone' => ($id === 1) ? new \map\Zone() : new \map\Zone(['id' => $id, 'name' => substr($name, strlen('Parcelle '))]),
				'lastDate' => '2026-09-30', 'lastRain' => 12.0, 'cumulative' => 1046.5, 'cumulativeYear' => 2026, 'cumulativeRecent' => 12.0,
			]);
		}

		$eWaterReadingLast = new WaterReading(['date' => '2026-09-30', 'consumption' => 16.0]);
		$cWaterMeter = new \Collection();

		foreach(array_slice(self::WATER_METERS, 0, $waterMeters, TRUE) as $id => $name) {
			$cWaterMeter[$id] = new WaterMeter(['id' => $id, 'structure' => $this->eStructure, 'status' => WaterMeter::ACTIVE, 'name' => $name, 'year' => 16.0, 'eWaterReadingLast' => $eWaterReadingLast]);
		}

		return new ToolUi()->getList($this->eStructure, [], $cGauge, new \Collection(), [], ['cWaterMeter' => $cWaterMeter, 'year' => 16.0 * $waterMeters, 'eWaterReadingLast' => $eWaterReadingLast]);

	}

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
	}

}
?>
