<?php
namespace plant;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les espèces d'une ferme, leurs variétés et leurs calibres au téléphone. Sous son nom, un rang dit ce qu'il a et tait ce
 * qu'il n'a pas. Une espèce ouvre son menu, une variété et un calibre ouvrent leur modification, d'où on les supprime.
 * Qui ne gère pas la ferme garde les valeurs, et son rang n'ouvre que des pages à lire.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), sauf ce que le bureau garde, lu sur la page servie. Le
 * rendu à 360 px se juge dans Chrome. Espèces, variétés et calibres sont écrits à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=plant file=PhonePlant
 */
class PhonePlantTest extends \Test {

	use \main\PhoneFixture;

	/** Une structure du décor, citée par les adresses attendues et jamais lue. */
	private const int STRUCTURE = \structure\FixtureLib::F1;

	private const int CARROT = 62001;
	private const int PARSNIP = 62002;

	/** L'adresse d'une espèce se compose sur la structure ouverte. */
	public function setUp(): void {
		\structure\Structure::setConnected($this->getStructure(TRUE));
	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	/** Un « 0 » ou un tiret, sans tête au-dessus d'eux, ne nommeraient rien : seul ce que l'espèce a se lit sous son nom. */
	public function testSpeciesSaysOnlyWhatItHas(): void {

		$cPlant = new \Collection([
			1 => $this->getPlant(1, 'Carotte', ['varieties' => 6, 'sizes' => 3, 'plantsSafetyMargin' => 10, 'seedsSafetyMargin' => 10]),
			2 => $this->getPlant(2, 'Panais', ['varieties' => 1, 'sizes' => 1, 'plantsSafetyMargin' => 10, 'seedsSafetyMargin' => 15]),
			3 => $this->getPlant(3, 'Poireau', ['varieties' => 2, 'plantsSafetyMargin' => 5]),
			4 => $this->getPlant(4, 'Navet', ['sizes' => 2, 'plantsSafetyMargin' => 0, 'seedsSafetyMargin' => 8]),
			5 => $this->getPlant(5, 'Ail', ['plantsSafetyMargin' => 0, 'seedsSafetyMargin' => 0]),
			6 => $this->getPlant(6, 'Courge <b>'),
		]);

		$this->assertEquals([
			['Carotte', '6 variétés · 3 calibres · marge de sécurité de 10 %'],
			['Panais', '1 variété · 1 calibre · marge 10 % plants, 15 % semences'],
			['Poireau', '2 variétés · marge de 5 % en plants'],
			['Navet', '2 calibres · marge de 8 % en semences'],
			['Ail'],
			['Courge <b>'],
		], array_map($this->getShown(...), $rows = $this->getPlantRows(TRUE, $cPlant)), 'chaque espèce dit ses variétés, ses calibres et ses marges, et aucune ne dit ce qu\'elle n\'a pas');

		$line = $rows[1]->querySelector('.util-annotation');

		$this->assertFalse($line->matches('.util-text-ellipsis'), 'une marge ne se coupe pas');
		$this->assertEquals(["1\u{a0}variété", '·', "1\u{a0}calibre", '·', "marge\u{a0}10\u{a0}%\u{a0}plants,\u{a0}15\u{a0}%\u{a0}semences"], explode(' ', $line->textContent), 'la phrase passe à la ligne entre deux valeurs, jamais entre un nombre et son unité');

	}

	/** Le rang entier ouvre un seul menu. Il commence par la page que le nom ouvre au bureau, et chaque geste vise son espèce. */
	public function testSpeciesOpensItsMenu(): void {

		$rows = $this->getPlantRows(TRUE, $this->getPlants());

		$this->assertEquals([TRUE, TRUE], array_map(fn(\Dom\Element $row) => $row->matches('.util-table-row-open:has(> .util-table-stack-action > .util-table-row-menu[data-dropdown])'), $rows), 'le rang entier ouvre son menu');

		$this->assertEquals([
			['Carotte', [
				['Voir l\'espèce', '/ferme/'.self::STRUCTURE.'/espece/7'],
				['Modifier l\'espèce', '/plant/plant:update?structure='.self::STRUCTURE.'&id=7'],
				['Gérer les variétés', '/plant/variety?id='.self::STRUCTURE.'&plant=7'],
				['Gérer les calibres', '/plant/size?id='.self::STRUCTURE.'&plant=7'],
			]],
			['Courge <b> du village', [
				['Voir l\'espèce', '/ferme/'.self::STRUCTURE.'/espece/8'],
				['Modifier l\'espèce', '/plant/plant:update?structure='.self::STRUCTURE.'&id=8'],
				['Gérer les variétés', '/plant/variety?id='.self::STRUCTURE.'&plant=8'],
				['Gérer les calibres', '/plant/size?id='.self::STRUCTURE.'&plant=8'],
				['Supprimer l\'espèce', '/plant/plant:doDelete', (string)self::STRUCTURE, '8', 'Supprimer cette espèce ?'],
			]],
		], array_map($this->getMenu(...), $rows), 'le menu nomme son espèce, et seule une espèce propre se supprime, après confirmation');

		$this->assertEquals([
			[TRUE, (string)self::STRUCTURE, '7', Plant::INACTIVE],
			[FALSE, (string)self::STRUCTURE, '8', Plant::ACTIVE],
		], array_map(fn(\Dom\Element $row) => [
			$row->querySelector('.field-switch')?->matches('.field-switch-on:not(.field-switch-off)'),
			...array_map(fn(string $name) => $row->querySelector('.field-switch[data-ajax="/plant/plant:doUpdateStatus"]')?->getAttribute($name), ['post-structure', 'post-id', 'post-status']),
		], $rows), 'l\'interrupteur montre l\'état de son espèce, la vise, et demande l\'état qu\'elle n\'a pas');

	}

	/** Sans menu, le rang d'un salarié n'ouvrirait rien au téléphone, où les nombres qui mènent aux variétés sont cachés. */
	public function testReaderMenuOnlyOpensPages(): void {

		$cPlant = $this->getPlants();

		$this->assertEquals([
			['Carotte', [
				['Voir l\'espèce', '/ferme/'.self::STRUCTURE.'/espece/7'],
				['Voir les variétés', '/plant/variety?id='.self::STRUCTURE.'&plant=7'],
				['Voir les calibres', '/plant/size?id='.self::STRUCTURE.'&plant=7'],
			]],
			['Courge <b> du village', [
				['Voir l\'espèce', '/ferme/'.self::STRUCTURE.'/espece/8'],
				['Voir les variétés', '/plant/variety?id='.self::STRUCTURE.'&plant=8'],
				['Voir les calibres', '/plant/size?id='.self::STRUCTURE.'&plant=8'],
			]],
		], array_map($this->getMenu(...), $this->getPlantRows(FALSE, $cPlant)), 'le menu n\'ouvre que trois pages à lire');

		$isPhoneOnly = fn(bool $canManage) => array_map(fn(\Dom\Element $button) => $button->matches('.util-table-stack-card-only'), iterator_to_array($this->getServedDocument(new PlantUi()->getManage($this->getStructure($canManage), $cPlant))->querySelectorAll('tbody .util-table-stack-action [data-dropdown]')));

		$this->assertEquals([TRUE, TRUE], $isPhoneOnly(FALSE), 'le bureau d\'un salarié reste sans roue');
		$this->assertEquals([FALSE, FALSE], $isPhoneOnly(TRUE), 'celui d\'un administrateur la garde');

	}

	/** Les intitulés du bureau nomment des colonnes que la carte n'a pas, et la page servie garde tout ce que la carte cache. */
	public function testDesktopKeepsItsColumns(): void {

		$cPlant = new \Collection([
			7 => $this->getPlant(7, 'Carotte', ['fqn' => 'carotte', 'sizes' => 3, 'plantsSafetyMargin' => 10, 'family' => new \reference\PlantFamily(['id' => 2, 'name' => 'Apiacées', 'fqn' => 'apiacees'])]),
		]);

		$html = new PlantUi()->getManage($this->getStructure(TRUE), $cPlant);
		$document = $this->getServedDocument($html);

		$this->assertEquals(['Nom', 'Variétés', 'Calibres', 'Marges de sécurité', 'Famille', 'Activé'], $this->getPhoneHead($document), 'le bureau garde ses intitulés, une fois chacun');
		$this->assertEquals([], $this->getPhoneHead($this->getPhoneDocument($html)), 'le téléphone n\'en montre aucun');
		$this->assertEquals(['0', '3', 'Plants 10 %', 'Apiacées'], array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('tbody .util-table-stack-table-only'))), 'chaque colonne garde sa valeur, zéro compris');

	}

	/**
	 * Une variété dit ses valeurs renseignées, chacune avec son unité, et sa culture quand elle n'a pas celle de l'espèce. Son
	 * poids finit la première rangée, et la tête dit une fois de quoi.
	 */
	public function testVarietySaysItsMeasuresWithTheirUnits(): void {

		$seller = new \work\Supplier(['id' => 1, 'name' => 'Graines <b> du Moulin']);
		$nursery = new \work\Supplier(['id' => 2, 'name' => 'Pépinière <i> Martin']);

		$cVariety = new \Collection([
			1 => $this->getVariety(1, 'Colmar', ['weightSeed1000' => 1.15, 'numberPlantKilogram' => 45, 'supplierSeed' => $seller, 'supplierPlant' => $nursery, 'oepp' => self::PARSNIP]),
			2 => $this->getVariety(2, 'Nerac', ['numberPlantKilogram' => 1, 'supplierSeed' => $nursery, 'supplierPlant' => $nursery]),
			3 => $this->getVariety(3, 'Rothild', ['supplierPlant' => $nursery, 'oepp' => self::CARROT]),
			4 => $this->getVariety(4, 'Oxhella <i>'),
			5 => $this->getVariety(5, 'Jaune du Doubs'),
			6 => $this->getVariety(6, 'Touchon', ['weightSeed1000' => 12.0]),
		]);

		$rows = $this->getVarietyRows(TRUE, $cVariety, ['plant' => [7 => self::CARROT], 'variety' => [4 => NULL, 5 => self::PARSNIP]]);

		$this->assertEquals([
			['Colmar', '45 plants au kg · Graines <b> du Moulin · Pépinière <i> Martin en plants · Panais au registre phytosanitaire'],
			['Nerac', '1 plant au kg · Pépinière <i> Martin en semences et plants'],
			['Rothild', 'Pépinière <i> Martin en plants'],
			['Oxhella <i>'],
			['Jaune du Doubs', 'Panais au registre phytosanitaire'],
			['Touchon'],
		], array_map($this->getShown(...), $rows), 'chaque valeur avec son unité, rien pour celles qui manquent');

		$this->assertEquals([['1,15 g'], [], [], [], [], ['12 g']], array_map(fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('.util-table-stack-action-text'))), $rows), 'le poids sur la rangée du nom, et rien sans poids');

	}

	/** Un poids sans son nom ne se comprendrait pas, et une tête sans poids ne nommerait que ce que dit le titre du panneau. */
	public function testVarietyHeadNamesTheWeight(): void {

		$getDocuments = function(bool $canManage, array $weights): array {

			$cVariety = new \Collection(array_map(fn(?float $weight) => $this->getVariety(21, 'Colmar', ['weightSeed1000' => $weight]), $weights));
			$html = new VarietyUi()->displayByPlant($this->getStructure($canManage), $this->getPlants()[7], $cVariety, ['plant' => [7 => self::CARROT], 'variety' => []])->body;

			return [$this->getServedDocument($html), $this->getPhoneDocument($html)];

		};

		[$document, $documentPhone] = $getDocuments(TRUE, [NULL, 1.15]);

		$this->assertEquals(['Variété', 'Poids pour 1000 graines'], $this->getPhoneHead($documentPhone), 'la tête du téléphone nomme le poids une fois');
		$this->assertEquals(['Nom', 'Fournisseurde semences', 'Fournisseurde plants', 'SemencesPoids pour 1000', 'PlantsNombre pour 1 kg', 'Culture au registrephytosanitaire'], array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('thead th.util-table-stack-table-only'))), 'le bureau garde ses intitulés');

		$getColumns = fn(string $selector) => $document->querySelectorAll($selector.':not(.util-table-stack-card-only)')->length;

		$this->assertEquals([7, 7, 7], [$getColumns('thead th'), $getColumns('tbody tr:first-child > td'), $getColumns('tbody tr:last-child > td')], 'le bureau ne prend pas une colonne de plus');

		$this->assertEquals([], $this->getPhoneHead($getDocuments(TRUE, [NULL, NULL])[1]), 'aucune tête quand aucune variété n\'a de poids');

		// La dernière cellule de la tête tient la place du crayon : chez qui lit, sans crayon, elle décalerait le nom du poids
		$getEnds = fn(\Dom\HTMLDocument $document) => [$document->querySelectorAll('thead th:empty')->length, $document->querySelectorAll('tbody tr:last-child .asset-icon-pencil')->length];

		$this->assertEquals([1, 1], $getEnds($documentPhone), 'la tête garde la place du crayon');
		$this->assertEquals([0, 0], $getEnds($getDocuments(FALSE, [NULL, 1.15])[1]), 'et ne la garde pas chez qui lit');

	}

	/**
	 * Le calibre courant, compté dans le rendement et sans commentaire, n'a que son nom. Un commentaire tient sur une ligne : ses
	 * paragraphes ne se collent pas, un mot en gras garde sa ponctuation contre lui, et une balise saisie se lit telle quelle.
	 */
	public function testSizeSaysItsExclusionAndItsComment(): void {

		$cSize = new \Collection([
			1 => $this->getSize(1, 'Moyen'),
			2 => $this->getSize(2, 'Grosse <i>', ['yield' => FALSE]),
			3 => $this->getSize(3, 'Petite', ['comment' => '<p>Garder en <b>botte</b>, lavée.</p>']),
			4 => $this->getSize(4, 'Fendue', ['yield' => FALSE, 'comment' => '<p>Part en <b>soupe</b>.</p><p>À &lt; 25 mm<br/>Triée</p>']),
			5 => $this->getSize(5, 'Longue', ['yield' => FALSE, 'comment' => '<p> </p>']),
			6 => $this->getSize(6, 'Tordue', ['comment' => '<p>Vendre en <span>botte</span>, lavée.</p>']),
			7 => $this->getSize(7, 'Ronde', ['comment' => '<p>Voir <a href="https://example.org/">la fiche</a>, à jour.</p>']),
			8 => $this->getSize(8, 'Courte', ['comment' => '<p>Moins de &lt;b&gt;25&lt;/b&gt; mm</p>']),
		]);

		$this->assertEquals([
			['Moyen'],
			['Grosse <i>', 'exclu du rendement'],
			['Petite', 'Garder en botte, lavée.'],
			['Fendue', 'exclu du rendement · Part en soupe. À < 25 mm Triée'],
			['Longue', 'exclu du rendement'],
			['Tordue', 'Vendre en botte, lavée.'],
			['Ronde', 'Voir la fiche, à jour.'],
			['Courte', 'Moins de <b>25</b> mm'],
		], array_map($this->getShown(...), $this->getSizeRows(TRUE, $cSize)), 'l\'exclusion et le commentaire en une phrase, et « inclus » tu');

	}

	/** Un rang coupé ouvre sa modification, où tout se lit. Celui d'un salarié n'ouvre rien : sa seconde rangée n'est pas coupée. */
	public function testVarietyAndSizeOpenTheirUpdate(): void {

		$cVariety = new \Collection([
			21 => $this->getVariety(21, 'Colmar', ['weightSeed1000' => 1.15, 'numberPlantKilogram' => 30]),
			22 => $this->getVariety(22, 'Nerac', ['numberPlantKilogram' => 45]),
		]);

		$cSize = new \Collection([
			31 => $this->getSize(31, 'Moyen', ['yield' => FALSE]),
			32 => $this->getSize(32, 'Petite', ['yield' => FALSE]),
		]);

		$oepp = ['plant' => [7 => self::CARROT], 'variety' => []];

		foreach(['/plant/variety' => [$this->getVarietyRows(TRUE, $cVariety, $oepp), $this->getVarietyRows(FALSE, $cVariety, $oepp), [21, 22]], '/plant/size' => [$this->getSizeRows(TRUE, $cSize), $this->getSizeRows(FALSE, $cSize), [31, 32]]] as $url => [$rows, $rowsReader, $ids]) {

			$this->assertEquals(array_map(fn(int $id) => [$url.':update?structure='.self::STRUCTURE.'&id='.$id], $ids), array_map(fn(\Dom\Element $row) => array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('a, button, [data-ajax]'))), $rows), $url.' : le rang n\'a qu\'un geste, qui modifie sa ligne');
			$this->assertEquals([TRUE, TRUE], array_map(fn(\Dom\Element $row) => $row->matches('.util-table-row-open:has(> .util-table-stack-action > a > .asset-icon-pencil)'), $rows), $url.' : le rang entier l\'ouvre, et finit par un crayon');
			$this->assertEquals([TRUE, TRUE], array_map(fn(\Dom\Element $row) => $row->querySelector('.util-annotation')?->matches('.util-text-ellipsis'), $rows), $url.' : une seule rangée sous le nom');

			$this->assertEquals([0, 0], array_map(fn(\Dom\Element $row) => $row->querySelectorAll('a, button, [data-ajax]')->length, $rowsReader), $url.' : aucun geste pour qui lit');
			$this->assertEquals([FALSE, FALSE], array_map(fn(\Dom\Element $row) => $row->matches('.util-table-row-open'), $rowsReader), $url.' : son rang ne se donne pas pour un bouton');
			$this->assertEquals([FALSE, FALSE], array_map(fn(\Dom\Element $row) => $row->querySelector('.util-annotation')?->matches('.util-text-ellipsis'), $rowsReader), $url.' : sa seconde rangée se lit en entier');

		}

	}

	/** Le bureau garde la roue et la corbeille de chaque ligne, et la correction d'une mesure à sa place. */
	public function testDesktopKeepsTheGesturesOfARow(): void {

		$panelVariety = new VarietyUi()->displayByPlant($this->getStructure(TRUE), $this->getPlants()[7], new \Collection([21 => $this->getVariety(21, 'Colmar')]), ['plant' => [7 => self::CARROT], 'variety' => []]);
		$panelSize = new SizeUi()->displayByPlant($this->getStructure(TRUE), $this->getPlants()[7], new \Collection([31 => $this->getSize(31, 'Moyen')]));

		foreach([[$panelVariety, '/plant/variety', '21'], [$panelSize, '/plant/size', '31']] as [$panel, $url, $id]) {

			$cell = $this->getServedDocument($panel->body)->querySelector('tbody tr > td:last-child');

			$this->assertEquals([TRUE, $url.':update?structure='.self::STRUCTURE.'&id='.$id, $url.':doDelete', $id, TRUE], [
				$cell?->matches('.util-table-stack-table-only'),
				$cell?->querySelector('a[href]')?->getAttribute('href'),
				...array_map(fn(string $name) => $cell?->querySelector('[data-ajax]')?->getAttribute($name), ['data-ajax', 'post-id']),
				$cell?->querySelector('[data-ajax]')?->hasAttribute('data-confirm'),
			], $url.' : la dernière colonne modifie et supprime la ligne');

		}

		$this->assertEquals(['supplierSeed', 'supplierPlant', 'weightSeed1000', 'numberPlantKilogram'], array_map(fn(\Dom\Element $node) => $node->getAttribute('post-property'), iterator_to_array($this->getServedDocument($panelVariety->body)->querySelectorAll('tbody .util-table-stack-table-only [post-property]'))), 'les quatre mesures se corrigent encore à leur place');

	}

	/** Le rang ne mène qu'à la modification : au téléphone, la suppression n'a pas d'autre chemin que ce panneau. */
	public function testUpdatePanelDeletesOnThePhone(): void {

		$panelVariety = new VarietyUi()->update($this->getVariety(21, 'Colmar', ['plant' => $this->getPlants()[7], 'oeppInherited' => self::CARROT]));
		$panelSize = new SizeUi()->update($this->getSize(31, 'Moyen', ['plant' => $this->getPlants()[7]]));

		foreach([[$panelVariety, '/plant/variety:doDelete', '21', 'Supprimer cette variété ?'], [$panelSize, '/plant/size:doDelete', '31', 'Supprimer ce calibre ?']] as [$panel, $url, $id, $confirm]) {

			$links = iterator_to_array($this->getServedDocument($panel->body)->querySelectorAll('[data-ajax$=":doDelete"]'));

			$this->assertEquals([[$url, (string)self::STRUCTURE, $id, $confirm, 'panel', TRUE]], array_map(fn(\Dom\Element $link) => [
				...array_map(fn(string $name) => $link->getAttribute($name), ['data-ajax', 'post-structure', 'post-id', 'data-confirm', 'data-ajax-origin']),
				$link->matches('.hide-md-up'),
			], $links), 'le panneau supprime sa ligne après confirmation, au téléphone seulement');

		}

	}

	/**
	 * Supprimée depuis sa modification, une ligne laisse un panneau qui n'a plus d'objet : la réponse revient à la liste.
	 * Depuis la liste, elle la recharge.
	 */
	public function testDeleteGoesBackFromThePanel(): void {

		foreach(['plant/variety', 'plant/size'] as $request) {
			$this->assertEquals([[['moveHistory', [-1]]], []], $this->getDeleteResponse($request, 'panel'), $request.' : depuis la modification, retour à la liste, sans relire la ligne supprimée');
			$this->assertEquals([[], [['ajaxReload', NULL, TRUE, FALSE, '']]], $this->getDeleteResponse($request, NULL), $request.' : depuis la liste, elle se relit à sa place');
		}

	}

	/** La réponse d'une suppression selon l'écran d'où elle part : ses retours dans l'historique, puis ses rechargements. */
	private function getDeleteResponse(string $request, ?string $origin): array {

		$requestedOrigin = new \ReflectionProperty(\Route::class, 'requestedOrigin');
		$requestedOriginInitial = $requestedOrigin->getValue();

		try {
			$requestedOrigin->setValue(NULL, $origin);
			$output = new \ReflectionMethod(\View::class, 'getOutput')->invoke($this->getView($request, 'doDelete'), new \stdClass(), NULL);
		} finally {
			$requestedOrigin->setValue(NULL, $requestedOriginInitial);
		}

		$calls = array_merge(...array_column(array_filter($output['__instructions'], fn(array $instruction) => $instruction[0] === 'js'), 1));

		return [
			array_values(array_filter($calls, fn(array $call) => $call[0] === 'moveHistory')),
			$output['__redirect'] ?? [],
		];

	}

	/** Les textes d'un rang, son nom puis sa seconde rangée, sans son menu. Une cellule vide ou une valeur de trop s'y lit. */
	private function getShown(\Dom\Element $row): array {

		$cells = array_filter(iterator_to_array($row->children), fn(\Dom\Element $cell) => $cell->matches('.util-table-stack-action, .td-min-content') === FALSE);

		return array_values(array_map($this->getPhoneText(...), $cells));

	}

	/** Le titre du menu d'un rang, puis chaque entrée : son libellé et sa page, ou son geste, sa cible et sa confirmation. */
	private function getMenu(\Dom\Element $row): array {

		return [
			$this->getPhoneText($row->querySelector('.util-table-stack-action .dropdown-title')),
			array_map(fn(\Dom\Element $item) => $item->hasAttribute('data-ajax') ?
				[$this->getPhoneText($item), ...array_map(fn(string $name) => $item->getAttribute($name), ['data-ajax', 'post-structure', 'post-id', 'data-confirm'])] :
				[$this->getPhoneText($item), $item->getAttribute('href')], iterator_to_array($row->querySelectorAll('.util-table-stack-action .dropdown-item'))),
		];

	}

	private function getPlantRows(bool $canManage, \Collection $cPlant): array {
		return $this->getRows(new PlantUi()->getManage($this->getStructure($canManage), $cPlant), $cPlant->count());
	}

	private function getVarietyRows(bool $canManage, \Collection $cVariety, array $oepp): array {

		$eStructure = $this->getStructure($canManage);
		$cVariety->map(fn(Variety $eVariety) => $eVariety['structure'] = $eStructure);

		return $this->getRows(new VarietyUi()->displayByPlant($eStructure, $this->getPlants()[7], $cVariety, $oepp)->body, $cVariety->count());

	}

	private function getSizeRows(bool $canManage, \Collection $cSize): array {
		return $this->getRows(new SizeUi()->displayByPlant($this->getStructure($canManage), $this->getPlants()[7], $cSize)->body, $cSize->count());
	}

	private function getRows(string $html, int $expected): array {

		$rows = iterator_to_array($this->getPhoneDocument($html)->querySelectorAll('table.util-list-cards > tbody > tr'));

		$this->assertEquals($expected, count($rows), 'un rang par élément');

		return $rows;

	}

	/** Une copie du référentiel, active, et une espèce propre, désactivée : un geste qui vise la voisine se lit dans la différence. */
	private function getPlants(): \Collection {

		return new \Collection([
			7 => $this->getPlant(7, 'Carotte', ['fqn' => 'carotte', 'varieties' => 6]),
			8 => $this->getPlant(8, 'Courge <b> du village', ['status' => Plant::INACTIVE]),
		]);

	}

	private function getPlant(int $id, string $name, array $values = []): Plant {

		return new Plant($values + [
			'id' => $id,
			'name' => $name,
			'fqn' => NULL,
			'structure' => $this->getStructure(TRUE),
			'family' => new \reference\PlantFamily(),
			'vignette' => NULL,
			'color' => '#aa0000',
			'varieties' => NULL,
			'sizes' => NULL,
			'plantsSafetyMargin' => NULL,
			'seedsSafetyMargin' => NULL,
			'status' => Plant::ACTIVE,
			'eNoteCreate' => new \note\Note(),
		]);

	}

	private function getVariety(int $id, string $name, array $values = []): Variety {

		return new Variety($values + [
			'id' => $id,
			'name' => $name,
			'structure' => $this->getStructure(TRUE),
			'supplierSeed' => new \work\Supplier(),
			'supplierPlant' => new \work\Supplier(),
			'weightSeed1000' => NULL,
			'numberPlantKilogram' => NULL,
			'stock' => NULL,
			'oepp' => NULL,
		]);

	}

	private function getSize(int $id, string $name, array $values = []): Size {
		return new Size($values + ['id' => $id, 'name' => $name, 'structure' => $this->getStructure(TRUE), 'yield' => TRUE, 'comment' => NULL]);
	}

	/** Le droit se pose sans compte ni base : ces écrans ne lisent que `canManage()`. */
	private function getStructure(bool $canManage): \structure\Structure {

		$eStructure = new class(['id' => self::STRUCTURE, 'type' => \structure\Structure::PRODUCER]) extends \structure\Structure {

			public bool $isManager = FALSE;

			public function canManage(): bool {
				return $this->isManager;
			}

		};

		$eStructure->isManager = $canManage;

		return $eStructure;

	}

}
?>
