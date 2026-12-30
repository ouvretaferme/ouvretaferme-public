<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les livraisons d'une boutique et ses modes de livraison, au téléphone : l'état d'une livraison ne s'y lit qu'une fois,
 * chaque catalogue d'un producteur garde sa ligne, un producteur sans catalogue ou parti le dit, chaque borne de la prise
 * des commandes a son libellé, chaque case d'un mode dit son jour, et un rang s'ouvre sur son menu.
 *
 * Un cas ne lit que ce qu'une largeur montre (`PhoneFixture`). Le rendu à 360 px se juge dans Chrome, comme la largeur du
 * champ d'une heure, qui ne tient qu'à la feuille.
 *
 * Lancement : dev/test package=shop file=PhoneDates
 */
class PhoneDatesTest extends ShopPageFixtureTest {

	use \structure\PageReplayFixture;
	use \main\PhoneFixture;

	private const int OTHER_PRODUCER = 2000000000;

	private \user\User $eUserInitial;

	public function setUp(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->forgetConnection();

		parent::setUp();

		\user\ConnectionLib::setOnline($this->getAdmin());

	}

	// Les droits se lisent dans une propriété de processus : ceux qu'un cas invente suivraient les méthodes et les fichiers suivants
	public function tearDown(): void {

		$this->forgetConnection();
		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	/** L'état d'une livraison ouverte sur la page : dans une bande au téléphone, dans la pastille de son titre au bureau. */
	public function testTheStateOfADeliveryIsReadOnce(): void {

		$eShop = $this->createShop();

		$day = fn(string $datetime) => \util\DateUi::textual(substr($datetime, 0, 10), \util\DateUi::DAY_MONTH);

		$eDateOpen = $this->createDate($eShop, 3);
		$eDateSoon = $this->createDate($eShop, 10);
		$eDateEnded = $this->createDate($eShop, 12);
		$this->updateOrder($eDateEnded, -3, -1);
		$eDateOffline = $this->createDate($eShop, 16, Date::INACTIVE);
		$eDatePast = $this->createDate($eShop, -3);

		foreach([
			'Commandes ouvertes jusqu\'au '.$day($eDateOpen['orderEndAt']) => $eDateOpen,
			'Ventes ouvertes le '.$day($eDateSoon['orderStartAt']) => $eDateSoon,
			'Fermées depuis le '.$day($eDateEnded['orderEndAt']) => $eDateEnded,
			'Hors ligne' => $eDateOffline,
			'Terminé' => $eDatePast,
		] as $state => $eDate) {
			$this->assertEquals(['phone' => [[$state], []], 'desktop' => [[], [$state]]], $this->getStates($eShop, $eDate), 'la livraison « '.$state.' » : ses bandes, puis sa pastille');
		}

		// La boutique fermée prend le pas sur les commandes d'une livraison à venir, sans effacer qu'une autre est livrée
		$eShop['status'] = Shop::CLOSED;
		ShopLib::update($eShop, ['status']);

		$this->assertEquals(['phone' => [['Boutique fermée'], []], 'desktop' => [['Boutique fermée'], ['Fermées']]], $this->getStates($eShop, $eDateOpen), 'une livraison à venir d\'une boutique fermée n\'a qu\'une bande');
		$this->assertEquals(['phone' => [['Terminé', 'Boutique fermée'], []], 'desktop' => [['Boutique fermée'], ['Terminé']]], $this->getStates($eShop, $eDatePast), 'une livraison passée d\'une boutique fermée');

	}

	/** Le producteur, puis chacun de ses catalogues avec ce qu'il vend, son rayon et son commutateur, pour qui tient la boutique. */
	public function testEachCatalogKeepsItsLineForTheOwner(): void {

		$phone = $this->renderStructures($this->eStructure);

		$this->assertEquals([
			[$this->eStructure['name'], [
				['Paniers <b>', 'Légumes · 42 produits', 'image', '/catalog/catalog:show?id=1', 'on', 'catalog 1 status 0'],
				['Plants', '1 produit', NULL, '/catalog/catalog:show?id=2', 'off', 'catalog 2 status 1'],
			]],
			['Jardin du Haut', [
				['Miels', 'Épicerie · 3 produits', NULL, '/catalog/catalog:show?id=3', 'on', 'catalog 3 status 0'],
			]],
		], $this->readStructures($phone), 'chaque catalogue avec ses valeurs, sous son producteur');

		$producers = ShopUi::producersUrl($this->eStructure, new Shop(['id' => 1]));

		$this->assertEquals([
			[$this->eStructure['name'], ['Voir ses catalogues' => $producers, 'Changer son rayon' => $producers]],
			['Jardin du Haut', ['Voir ses catalogues' => $producers, 'Changer son rayon' => $producers, 'Retirer de la boutique' => '/shop/share:doDelete 12']],
		], $this->readMenus($phone, '.util-deck-head.util-table-row-open'), 'le menu qu\'ouvre chaque producteur');

	}

	/** Qui vend dans la boutique d'un autre n'agit que sur ses catalogues ; qui ne peut rien écrire lit la même liste, sans geste. */
	public function testOnlyItsOwnCatalogsForAProducer(): void {

		$phone = $this->renderStructures($this->getForeign());

		$this->assertEquals([
			['on', 'catalog 1 status 0'], ['off', 'catalog 2 status 1'], ['on', NULL],
		], array_map(fn(array $row) => array_slice($row, 4), array_merge(...array_column($this->readStructures($phone), 1))), 'les commutateurs d\'un vendeur');
		$this->assertEquals([$this->eStructure['name']], array_column($this->readMenus($phone, '.util-deck-head.util-table-row-open'), 0), 'le seul producteur qui ouvre un menu');

		$rows = fn(array $structures) => array_map(fn(array $structure) => [$structure[0], array_map(fn(array $row) => array_slice($row, 0, 5), $structure[1])], $structures);

		$expected = $rows($this->readStructures($phone));

		$this->connectAs(['selling' => FALSE]);

		$phone = $this->renderStructures($this->getForeign());

		$this->assertEquals($expected, $rows($this->readStructures($phone)), 'la liste se lit sans le droit d\'écrire');
		$this->assertEquals([NULL, NULL, NULL], array_column(array_merge(...array_column($this->readStructures($phone), 1)), 5), 'aucun commutateur n\'agit');

	}

	/** Un producteur sans catalogue le dit sous sa commune, et qui tient la boutique lit qu'il n'a rien à y associer pour lui. */
	public function testAProducerWithoutCatalogSaysSo(): void {

		$phone = $this->renderStructures($this->eStructure, withoutCatalog: TRUE);

		$this->assertEquals([
			['Votre structure', [$this->eStructure['legalCity'], 'Aucun catalogue associé']],
			['', ['Riom', 'Aucun catalogue associé', 'Il associe ses catalogues lui-même, depuis sa propre boutique.']],
		], $this->readStructureNotes($phone), 'ce qui se lit sous chaque producteur');
		$this->assertEquals([[$this->eStructure['name'], []], ['Jardin du Haut', []]], $this->readStructures($phone), 'aucun catalogue');

	}

	/** Un producteur parti de la boutique reste lisible sur la livraison qu'il a servie, sans aucun geste. */
	public function testAGoneProducerSaysSo(): void {

		$phone = $this->renderStructures($this->eStructure, isGone: TRUE);

		$this->assertEquals([
			['Votre structure', [$this->eStructure['legalCity']]],
			['N\'est plus dans la boutique', ['Riom']],
		], $this->readStructureNotes($phone), 'ce qui se lit sous chaque producteur');
		$this->assertEquals(['Jardin du Haut', [['Miels', '3 produits', NULL, NULL, 'on', NULL]]], $this->readStructures($phone)[1], 'son catalogue, sans lien ni envoi');
		$this->assertEquals([$this->eStructure['name']], array_column($this->readMenus($phone, '.util-deck-head.util-table-row-open'), 0), 'le seul producteur qui ouvre un menu');

	}

	/** Chaque borne de la prise des commandes porte son libellé, à la création, où elle est due, comme à la modification. */
	public function testEachBoundOfTheOrdersHasItsLabel(): void {

		$eShop = $this->createShop();
		$eDate = $this->createDate($eShop, 10);

		$data = $this->replayPanel('create', ['shop' => $eShop['id'], 'structure' => $this->eStructure['id']]);
		$create = $this->getPhoneDocument(new DateUi()->create($data->e, $data->cProduct, $data->eDateBase)->body);

		$data = $this->replayPanel('update', ['id' => $eDate['id']]);
		$update = $this->getPhoneDocument(new DateUi()->update($data->e)->body);

		$this->assertEquals([['orderStartAt', 'Ouverture des commandes', TRUE], ['orderEndAt', 'Fin des commandes', TRUE]], $this->readBounds($create), 'à la création, les deux bornes sont dues');
		$this->assertEquals([['orderStartAt', 'Ouverture des commandes', FALSE], ['orderEndAt', 'Fin des commandes', FALSE]], $this->readBounds($update), 'à la modification');

		$this->assertEquals([substr($eDate['orderStartAt'], 0, 16), substr($eDate['orderEndAt'], 0, 16)], array_map(
			fn(string $name) => substr(str_replace('T', ' ', $update->querySelector('input[name="'.$name.'"]')->getAttribute('value')), 0, 16),
			['orderStartAt', 'orderEndAt']
		), 'chaque champ porte sa valeur');

	}

	/** Sous le nom d'un mode, chaque case dit son jour, celui qu'elle enregistre ; un jour sans livraison n'a pas de case. */
	public function testEachBoxSaysItsDay(): void {

		$eDate = new Date(['structure' => $this->eStructure, 'ccPoint' => new \Collection([
			Point::PLACE => new \Collection([$this->getPoint(3), $this->getPoint(4)])
		])]);

		$points = array_replace(array_fill(1, 7, []), [2 => [3, 4], 6 => [4]]);

		$phone = $this->getPhoneDocument(new DateUi()->getCollectionPoints(new \util\FormUi(), $eDate, [2, 6], $points));

		$this->assertEquals([
			[['Mar.', 'points[2][] 3', TRUE], ['Sam.', 'points[6][] 3', FALSE]],
			[['Mar.', 'points[2][] 4', TRUE], ['Sam.', 'points[6][] 4', TRUE]],
		], array_map(fn(\Dom\Element $row) => array_map(function(\Dom\Element $cell): array {

			$input = $cell->querySelector('input');

			return [$cell->getAttribute('data-label'), $input->getAttribute('name').' '.$input->getAttribute('value'), $input->hasAttribute('checked')];

		}, iterator_to_array($row->querySelectorAll('[data-points-day]'))), iterator_to_array($phone->querySelectorAll('.util-table-labels-sm-down > .util-table-row'))), 'le jour écrit sur chaque case est celui qu\'elle envoie');

	}

	/** Un mode de livraison s'ouvre sur son menu, et ne dit plus que le nombre de ses boutiques. */
	public function testAPointOpensItsMenu(): void {

		$render = fn(string $mode) => new PointUi()->getPoint($mode, $this->eStructure, new Shop(), $this->getPoint(3), pointsUsed: [3 => [1, 2]]);

		$phone = $this->getPhoneDocument($render('write'));

		$this->assertEquals([['Halle <b>', ['Modifier' => '/shop/point:update?id=3', 'Supprimer' => '/shop/point:doDelete 3']]], $this->readMenus($phone, '.point-element.util-table-row-open'), 'les gestes du mode, sur lui-même');

		$this->assertEquals('2 boutiques', $this->getPhoneText($phone->querySelector('.point-name-used')), 'au téléphone');
		$this->assertEquals('Activé récemmentsur 2 boutiques', $this->getPhoneText($this->getDesktopDocument($render('write'))->querySelector('.point-name-used')), 'au bureau, sur deux lignes');

		// Le choix d'un client, puis le récapitulatif de sa commande
		foreach(['update', 'read'] as $mode) {
			$this->assertNoGesture($render($mode), 'mode '.$mode);
		}

		$this->connectAs(['selling' => TRUE]);
		$this->assertNoGesture($render('write'), 'sans le droit d\'administrer');

	}

	private function assertNoGesture(string $html, string $message): void {

		$document = $this->getServedDocument($html);

		$this->assertEquals('Halle <b>', $this->getPhoneText($document->querySelector('.point-element h4')), $message.' : le point se lit');
		$this->assertEquals(0, $document->querySelectorAll('.util-table-row-open, .dropdown-list, button, a')->length, $message.' : aucun geste');

	}

	/** Les bandes d'état d'une livraison ouverte sur la page, puis la pastille de son titre, au téléphone et au bureau. */
	private function getStates(Shop $eShop, Date $eDate): array {

		$h = $this->getBlock(new ShopManageUi()->getDates($this->eStructure, $this->runShopPage($eShop, ['date' => $eDate['id']])), 'date-'.$eDate['id']);

		if($h === '') {
			$h = $this->getBlock(new ShopManageUi()->getDates($this->eStructure, $this->runShopPage($eShop, ['date' => $eDate['id']])), 'date-row-'.$eDate['id']);
		}

		$desktop = $this->getDesktopDocument($h);

		foreach($desktop->querySelectorAll('.hide-sm-up') as $node) {
			$node->remove();
		}

		return array_map(fn(\Dom\HTMLDocument $document) => [
			array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.util-deck-band-state'))),
			array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.util-deck-title .badge'))),
		], ['phone' => $this->getPhoneDocument($h), 'desktop' => $desktop]);

	}

	/**
	 * L'onglet Producteurs d'une livraison dont `$eStructureShop` tient la boutique : la structure du test et une autre,
	 * toutes deux sans catalogue par `$withoutCatalog`, l'autre partie de la boutique par `$isGone`.
	 */
	private function renderStructures(\structure\Structure $eStructureShop, bool $withoutCatalog = FALSE, bool $isGone = FALSE): \Dom\HTMLDocument {

		$eStructureForeign = $this->getForeign();

		$cDepartment = new \Collection([
			5 => new Department(['id' => 5, 'icon' => 'legume', 'name' => 'Légumes']),
			6 => new Department(['id' => 6, 'icon' => NULL, 'name' => 'Épicerie']),
		]);

		$getRange = fn(int $catalog, string $name, int $offers, Department $eDepartment) => new Range([
			'id' => $catalog,
			'catalog' => new \catalog\Catalog(['id' => $catalog, 'name' => $name, 'offers' => $offers]),
			'department' => $eDepartment,
		]);

		$ccRange = new \Collection([
			$this->eStructure['id'] => new \Collection([$getRange(1, 'Paniers <b>', 42, $cDepartment[5]), $getRange(2, 'Plants', 1, new Department())]),
			self::OTHER_PRODUCER => new \Collection([$getRange(3, 'Miels', 3, $cDepartment[6])]),
		]);

		$eShop = new Shop(['id' => 1, 'structure' => $eStructureShop, 'shared' => TRUE, 'status' => Shop::OPEN]);

		$eShop['cShare'] = new \Collection([
			$this->eStructure['id'] => new Share(['id' => 11, 'shop' => $eShop, 'structure' => $this->eStructure]),
			self::OTHER_PRODUCER => new Share(['id' => 12, 'shop' => $eShop, 'structure' => $eStructureForeign]),
		]);

		$eDate = new Date(['id' => 7, 'structure' => $eStructureShop, 'status' => Date::ACTIVE, 'catalogs' => [1, 3], 'cCatalog' => new \Collection()]);

		if($withoutCatalog) {
			$ccRange = new \Collection();
			$eDate['catalogs'] = [];
		}

		// Son départ retire sa participation et ses catalogues de la boutique, la livraison garde celui qu'elle a vendu
		if($isGone) {
			$eShop['cShare']->offsetUnset(self::OTHER_PRODUCER);
			$ccRange->offsetUnset(self::OTHER_PRODUCER);
			$eDate['cCatalog'] = new \Collection([new \catalog\Catalog(['id' => 3, 'name' => 'Miels', 'offers' => 3, 'structure' => $eStructureForeign])]);
		}

		return $this->getPhoneDocument(new DateUi()->getStructures($this->eStructure, $eShop, $eDate, $cDepartment, $ccRange));

	}

	/** Chaque producteur avec ses catalogues : le nom, ce qui est écrit dessous, l'image de son rayon, l'adresse, l'état et ce qu'envoie le commutateur. */
	private function readStructures(\Dom\HTMLDocument $document): array {

		return array_map(fn(\Dom\Element $slot) => [
			$this->readStructureName($slot),
			array_map(function(\Dom\Element $row): array {

				$switch = $row->querySelector('[id^="catalog-switch-"]');

				return [
					trim($row->querySelector('.util-deck-row-name')->firstChild->textContent),
					$this->getPhoneText($row->querySelector('.util-annotation')),
					$row->querySelector('.util-annotation .util-vignette > .category-vignette') === NULL ? NULL : 'image',
					$row->querySelector('.util-deck-row-name > a')?->getAttribute('href'),
					$switch->getAttribute('post-status') === '0' ? 'on' : 'off',
					$switch->getAttribute('data-ajax') === '/shop/date:doUpdateCatalog' ? 'catalog '.$switch->getAttribute('post-catalog').' status '.$switch->getAttribute('post-status') : NULL,
				];

			}, iterator_to_array($slot->querySelectorAll('.util-deck-row'))),
		], iterator_to_array($document->querySelectorAll('.util-deck-slot')));

	}

	/** Ce qui se lit avec le nom de chaque producteur : la pastille qui le suit, puis chaque ligne dessous. */
	private function readStructureNotes(\Dom\HTMLDocument $document): array {

		return array_map(fn(\Dom\Element $slot) => [
			$this->getPhoneText($slot->querySelector('.util-deck-title .badge')),
			array_map($this->getPhoneText(...), iterator_to_array($slot->querySelectorAll('.util-deck-body > p'))),
		], iterator_to_array($document->querySelectorAll('.util-deck-slot')));

	}

	/** Le nom d'un producteur, sans la pastille qui le suit. */
	private function readStructureName(\Dom\Element $slot): string {
		return trim($slot->querySelector('.util-deck-title')->firstChild->textContent);
	}

	/** Le menu de chaque rang qui s'ouvre : son titre, puis l'adresse ou l'envoi de chacun de ses gestes. */
	private function readMenus(\Dom\HTMLDocument $document, string $selector): array {

		return array_map(function(\Dom\Element $row): array {

			$gestures = [];

			foreach($row->querySelectorAll('.util-table-row-menu + .dropdown-list .dropdown-item') as $item) {
				$gestures[$this->getPhoneText($item)] = $item->getAttribute('href') ?? $item->getAttribute('data-ajax').' '.$item->getAttribute('post-id');
			}

			return [$this->getPhoneText($row->querySelector('.util-table-row-menu + .dropdown-list .dropdown-title')), $gestures];

		}, iterator_to_array($document->querySelectorAll($selector)));

	}

	/** Ce que prépare la page d'un panneau de livraison, ouverte par l'administrateur de la structure. */
	private function replayPanel(string $name, array $get): \stdClass {

		$data = new \stdClass();
		$thrown = $this->replayPage('shop/date', $name, 'GET', $this->getAdmin(), $get, data: $data, rethrow: TRUE);

		$this->assertTrue($thrown instanceof \ViewAction, 'le panneau shop/date:'.$name.' a rendu '.get_class($thrown));

		return $data;

	}

	/** Les champs de la rangée de la période : leur nom, leur libellé, et si celui-ci porte l'astérisque. */
	private function readBounds(\Dom\HTMLDocument $document): array {

		return array_map(fn(\Dom\Element $wrapper) => [
			$wrapper->querySelector('input')->getAttribute('name'),
			$this->getPhoneText($wrapper->querySelector('label')),
			$wrapper->querySelector('label .asset-icon-asterisk') !== NULL,
		], iterator_to_array($document->querySelectorAll('.util-fields-2 [data-wrapper^="order"]')));

	}

	private function getPoint(int $id): Point {

		return new Point([
			'id' => $id, 'structure' => $this->eStructure, 'type' => Point::PLACE, 'mode' => NULL,
			'name' => 'Halle <b>', 'description' => NULL, 'zone' => NULL, 'place' => 'Aurillac', 'address' => '12 place aux Herbes',
			'isDefault' => FALSE, 'orderMin' => NULL, 'shipping' => NULL, 'shippingUntil' => NULL, 'slotStart' => NULL, 'slotEnd' => NULL,
			'paymentCard' => NULL, 'paymentOffline' => NULL, 'paymentTransfer' => NULL, 'paymentWallet' => NULL,
			'upcomingDistributions' => 0, 'ePointDefaultNext' => new Point(),
		]);

	}

	private function getForeign(): \structure\Structure {
		return new \structure\Structure(['id' => self::OTHER_PRODUCER, 'name' => 'Jardin du Haut', 'logo' => NULL, 'defaultLogo' => NULL, 'legalCity' => 'Riom', 'type' => \structure\Structure::PRODUCER]);
	}

	/** Une personne de l'équipe, sans l'administration, avec les seuls droits de `$rights`. */
	private function connectAs(array $rights): void {

		$eUser = new \user\User(['id' => PHP_INT_MAX]);
		\user\ConnectionLib::setOnline($eUser);

		new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline')->setValue(NULL, [$eUser['id'] => new \Collection([
			$this->eStructure['id'] => new \structure\Member([
				'structure' => $this->eStructure,
				'role' => new \structure\Role(['admin' => FALSE] + $rights),
			]),
		])]);

	}

}
?>
