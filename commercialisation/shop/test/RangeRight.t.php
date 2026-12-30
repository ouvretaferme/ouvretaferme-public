<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/ShareFixture.php';

/**
 * Associer un catalogue à une boutique collective revient à qui gère la structure du catalogue, quand elle participe à
 * la boutique (décidé le 2026-12-07). Les autres membres lisent la boutique sans que l'écran leur propose le geste.
 *
 * Une fois associé, le catalogue se range dans un rayon de sa boutique (`doUpdateDepartment`) et s'en dissocie, en
 * quittant ou non ses livraisons ouvertes selon la réponse au formulaire (`doDissociate`).
 *
 * Décor : une boutique collective de F1, où F1 vend sans catalogue associé, une livraison à venir et un catalogue de F1,
 * posés dans la transaction de chaque méthode. S'y présentent l'administratrice de F1, ses trois membres qui ne la
 * gèrent pas et l'administrateur de F2. Aucun rôle du décor ne vend sans gérer, or les écrans de la boutique ne s'ouvrent
 * qu'à qui vend (`Structure::canSelling()`) : le test ouvre la vente à un membre de F1, en mémoire (`connectSeller()`).
 *
 * Lancement : dev/test package=shop file=RangeRight
 */
class RangeRightTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;
	use ShareFixture;

	const STRUCTURE = \structure\FixtureLib::F1;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';
	const EMAIL_ADMIN_OTHER = 'decor.f2.admin@example.org';

	const EMAILS_MEMBER = [
		'decor.f1.planning@example.org',
		'decor.f1.comptable@example.org',
		'decor.f1.observateur@example.org',
	];

	private \user\User $eUserInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	public function init(): void {

		parent::init();

		$this->eUserInitial = \user\ConnectionLib::getOnline();

	}

	public function tearDown(): void {

		$this->connect($this->eUserInitial);

		parent::tearDown();

	}

	public function testMemberRefused(): void {

		[$eShop, , $eCatalog] = $this->createJoined();

		foreach(self::EMAILS_MEMBER as $email) {

			$eUser = $this->connect($this->getUserByEmail($email));

			if($this->assertDecorPresent($this->eStructure->isMember() and $this->eStructure->canManage() === FALSE, $email.' est membre de F1 sans la gérer') === FALSE) {
				return;
			}

			$this->checkRefused($eUser, $this->eStructure, $eShop, $eCatalog, $email);

		}

		$this->checkRefused($this->connectSeller(), $this->eStructure, $eShop, $eCatalog, 'membre qui vend');

	}

	public function testManagerServed(): void {

		[$eShop, $eDate, $eCatalog] = $this->createJoined();

		$eUser = $this->connect($this->getUserByEmail(self::EMAIL_ADMIN));

		$thrown = $this->replayRange('create', 'GET', $eUser, $this->eStructure, $eShop, $eCatalog);
		$this->assertTrue($thrown instanceof \ViewAction, 'formulaire : '.$this->describeThrown($thrown));

		$this->assertTrue($this->canCreate($this->eStructure, $eShop), 'Range::canCreate()');

		$thrown = $this->replayRange('doCreate', 'POST', $eUser, $this->eStructure, $eShop, $eCatalog, [$eDate['id']]);
		$this->assertTrue($thrown instanceof \RedirectAction, 'association : '.$this->describeThrown($thrown));

		$this->assertTrue(RangeLib::hasCatalog($eShop, $eCatalog), 'le catalogue est associé à la boutique');
		$this->assertEquals([$eCatalog['id']], DateLib::getById($eDate['id'])['catalogs'], 'et servi par la livraison choisie');

	}

	/** Gérer sa structure ne suffit pas : elle participe à la boutique, sinon rien ne s'y associe. */
	public function testManagerOutsideRefused(): void {

		[$eShop, , $eCatalog] = $this->createJoined();

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$eUser = $this->connect($this->getUserByEmail(self::EMAIL_ADMIN_OTHER));

		if($this->assertDecorPresent($eStructureOther->canManage(), self::EMAIL_ADMIN_OTHER.' gère F2') === FALSE) {
			return;
		}

		$this->checkRefused($eUser, $eStructureOther, $eShop, $eCatalog, 'F2 hors de la boutique');
		$this->checkRefused($eUser, $this->eStructure, $eShop, $eCatalog, 'F2 au nom de F1');

		// Entrée dans la boutique, la même personne y associe ses catalogues
		$this->joinAsProducer($eShop, $eStructureOther);

		$thrown = $this->replayRange('create', 'GET', $eUser, $eStructureOther, $eShop, $eCatalog);
		$this->assertTrue($thrown instanceof \ViewAction, 'F2 dans la boutique : '.$this->describeThrown($thrown));

	}

	/** Qui tient la boutique modifie et retire l'association d'un producteur, il ne la crée pas à sa place. */
	public function testShopOwnerRefusedForProducer(): void {

		[$eShop, , $eCatalog] = $this->createJoined();

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$this->joinAsProducer($eShop, $eStructureOther);

		$eUser = $this->connect($this->getUserByEmail(self::EMAIL_ADMIN));

		if($this->assertDecorPresent($eShop->canWrite() and $eStructureOther->isMember() === FALSE, self::EMAIL_ADMIN.' gère la boutique sans être membre de F2') === FALSE) {
			return;
		}

		$this->checkRefused($eUser, $eStructureOther, $eShop, $eCatalog, 'F1 au nom de F2');

	}

	/**
	 * L'adresse de l'association ne se rend qu'à qui peut la suivre, dans les deux onglets de la boutique et dans les
	 * producteurs d'une livraison. Qui vend sans gérer garde ces écrans, la liste des producteurs comprise.
	 */
	public function testLinkFollowsRight(): void {

		[$eShop, $eDate] = $this->createJoined();

		$this->checkLink($this->connect($this->getUserByEmail(self::EMAIL_ADMIN)), $eShop, $eDate, TRUE, 'administratrice');

		$eUser = $this->connectSeller();

		if($this->assertDecorPresent($this->eStructure->canSelling() and $this->eStructure->canManage() === FALSE, 'un membre de F1 vend sans la gérer') === FALSE) {
			return;
		}

		$this->checkLink($eUser, $eShop, $eDate, FALSE, 'membre qui vend');

	}

	/**
	 * Chaque geste sur la boutique demande de vendre dans sa structure (`Shop::assertAll()`), sans la gérer. Lire ses
	 * ventes ne suffit pas : une ferme école les ouvre à tout compte connecté (`Structure::canSelling()`).
	 */
	public function testShopAssertFollowsSelling(): void {

		[$eShop] = $this->createJoined();

		$this->connectSeller();

		if($this->assertDecorPresent($this->eStructure->canWriteSelling() and $this->eStructure->canManage() === FALSE, 'un membre de F1 vend sans la gérer') === FALSE) {
			return;
		}

		$this->assertTrue($eShop->assertRead(), 'membre qui vend : la boutique se lit');

		$this->connect($this->getUserByEmail(self::EMAILS_MEMBER[0]));

		// Le type se pose en mémoire, sur la structure du décor et dans ce que relit celle de la boutique
		$producerTypes = new \ReflectionProperty(\structure\Structure::class, 'producerType');
		$producerTypesInitial = $producerTypes->getValue();
		$producerTypeInitial = $this->eStructure['producerType'];

		$producerTypes->setValue(NULL, [$this->eStructure['id'] => \structure\Structure::SCHOOL] + $producerTypesInitial);
		$this->eStructure['producerType'] = \structure\Structure::SCHOOL;

		try {

			if($this->assertDecorPresent($eShop->canRead() and $this->eStructure->canWriteSelling() === FALSE, 'F1 en ferme école ouvre la lecture de ses ventes à un membre qui ne vend pas') === FALSE) {
				return;
			}

			$this->assertFalse($eShop->assertRead(), 'lecteur d\'une ferme école : la boutique ne se lit pas');

		} finally {

			$producerTypes->setValue(NULL, $producerTypesInitial);
			$this->eStructure['producerType'] = $producerTypeInitial;

		}

	}

	/** Le retrait demandé sur les livraisons n'emporte que ce catalogue, dans cette seule boutique. */
	public function testDissociateRemovesTheCatalogFromTheDates(): void {

		[$eShop, $eDate, $eCatalog] = $this->createJoined();
		$eDateNext = $this->createDate($eShop, 10);
		$eCatalogOther = $this->createCatalog();

		[$eShopOther, $eDateOther] = $this->createJoined();

		$eRange = $this->associate($eShop, $eCatalog, [$eDate, $eDateNext]);
		$this->associate($eShop, $eCatalogOther, [$eDate, $eDateNext]);
		$this->associate($eShopOther, $eCatalog, [$eDateOther]);

		$this->assertEquals([$eCatalog['id'], $eCatalogOther['id']], $this->getCatalogs($eDate), 'contrôle du décor : les deux catalogues sont servis par la première livraison');
		$this->assertEquals([$eCatalog['id'], $eCatalogOther['id']], $this->getCatalogs($eDateNext), 'contrôle du décor : et par la suivante');

		$thrown = $this->replayAssociated('doDissociate', $eRange, ['date' => '1']);
		$this->assertTrue($thrown instanceof \ReloadAction, 'dissociation : '.$this->describeThrown($thrown));

		$this->assertFalse(RangeLib::hasCatalog($eShop, $eCatalog), 'le catalogue n\'est plus associé à la boutique');
		$this->assertEquals([$eCatalogOther['id']], $this->getCatalogs($eDate), 'il quitte la première livraison, où l\'autre catalogue reste');
		$this->assertEquals([$eCatalogOther['id']], $this->getCatalogs($eDateNext), 'il quitte aussi la suivante');

		$this->assertTrue(RangeLib::hasCatalog($eShop, $eCatalogOther), 'l\'autre catalogue reste associé');
		$this->assertTrue(RangeLib::hasCatalog($eShopOther, $eCatalog), 'le catalogue reste associé à une autre boutique');
		$this->assertEquals([$eCatalog['id']], $this->getCatalogs($eDateOther), 'et servi par la livraison de cette boutique');

	}

	/** La page demande s'il faut quitter les ventes en cours : une livraison passée garde les catalogues qu'elle a servis. */
	public function testDissociateKeepsThePastDates(): void {

		[$eShop, $eDate, $eCatalog] = $this->createJoined();
		$eDatePast = $this->createDate($eShop, -1, [$eCatalog['id']]);
		$eDateToday = $this->createDate($eShop, 0);
		$eDateContinuous = $this->createDate($eShop, NULL, [$eCatalog['id']]);

		$eRange = $this->associate($eShop, $eCatalog, [$eDate, $eDateToday]);

		$this->assertEquals([$eCatalog['id']], $this->getCatalogs($eDatePast), 'contrôle du décor : la livraison d\'hier sert le catalogue');
		$this->assertEquals([$eCatalog['id']], $this->getCatalogs($eDateToday), 'contrôle du décor : celle du jour aussi');
		$this->assertEquals([$eCatalog['id']], $this->getCatalogs($eDateContinuous), 'contrôle du décor : et la vente en continu');

		$thrown = $this->replayAssociated('doDissociate', $eRange, ['date' => '1']);
		$this->assertTrue($thrown instanceof \ReloadAction, 'dissociation : '.$this->describeThrown($thrown));

		$this->assertEquals([], $this->getCatalogs($eDate), 'le catalogue quitte la livraison à venir');
		$this->assertEquals([], $this->getCatalogs($eDateToday), 'il quitte celle du jour');
		$this->assertEquals([], $this->getCatalogs($eDateContinuous), 'et la vente en continu, qui n\'a pas de jour de livraison');
		$this->assertEquals([$eCatalog['id']], $this->getCatalogs($eDatePast), 'la livraison d\'hier le garde');

	}

	public function testDissociateKeepsTheDatesOnRequest(): void {

		[$eShop, $eDate, $eCatalog] = $this->createJoined();
		$eDateNext = $this->createDate($eShop, 10);
		$eCatalogOther = $this->createCatalog();

		$eRange = $this->associate($eShop, $eCatalog, [$eDate, $eDateNext]);
		$this->associate($eShop, $eCatalogOther, [$eDate, $eDateNext]);

		$thrown = $this->replayAssociated('doDissociate', $eRange, ['date' => '']);
		$this->assertEquals(['Range::missingDate'], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown), 'sans réponse sur les livraisons, la page la demande');
		$this->assertTrue(RangeLib::hasCatalog($eShop, $eCatalog), 'et le catalogue reste associé');

		$thrown = $this->replayAssociated('doDissociate', $eRange, ['date' => '0']);
		$this->assertTrue($thrown instanceof \ReloadAction, 'dissociation : '.$this->describeThrown($thrown));

		$this->assertFalse(RangeLib::hasCatalog($eShop, $eCatalog), 'le catalogue n\'est plus associé à la boutique');
		$this->assertTrue(RangeLib::hasCatalog($eShop, $eCatalogOther), 'l\'autre catalogue reste associé');
		$this->assertEquals([$eCatalog['id'], $eCatalogOther['id']], $this->getCatalogs($eDate), 'la première livraison garde ses deux catalogues');
		$this->assertEquals([$eCatalog['id'], $eCatalogOther['id']], $this->getCatalogs($eDateNext), 'la suivante aussi');

	}

	public function testDepartmentIsOneOfTheShop(): void {

		[$eShop, , $eCatalog] = $this->createJoined();
		[$eShopOther] = $this->createJoined();

		$eRange = $this->associate($eShop, $eCatalog, []);
		$eRangeOther = $this->associate($eShop, $this->createCatalog(), []);

		$eDepartment = $this->createDepartment($eShop);
		$eDepartmentForeign = $this->createDepartment($eShopOther);

		$thrown = $this->replayAssociated('doUpdateDepartment', $eRange, ['department' => (string)$eDepartment['id']]);
		$this->assertTrue($thrown instanceof \ReloadAction, 'rayon de la boutique : '.$this->describeThrown($thrown));

		$this->assertEquals($eDepartment['id'], $this->getDepartment($eRange), 'le catalogue est rangé dans le rayon choisi');
		$this->assertEquals(NULL, $this->getDepartment($eRangeOther), 'l\'autre catalogue de la boutique n\'est pas rangé avec lui');

		$thrown = $this->replayAssociated('doUpdateDepartment', $eRange, ['department' => (string)$eDepartmentForeign['id']]);
		$this->assertEquals(['Range::department.check'], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown), 'le rayon d\'une autre boutique est refusé');
		$this->assertEquals($eDepartment['id'], $this->getDepartment($eRange), 'et le catalogue garde le sien');

		$thrown = $this->replayAssociated('doUpdateDepartment', $eRange, ['department' => '']);
		$this->assertTrue($thrown instanceof \ReloadAction, 'pas de rayonnage : '.$this->describeThrown($thrown));
		$this->assertEquals(NULL, $this->getDepartment($eRange), 'sans rayonnage, le catalogue quitte son rayon');

	}

	/**
	 * Un catalogue associé par la page de l'administratrice, servi par les livraisons données.
	 *
	 * @param Date[] $dates
	 */
	private function associate(Shop $eShop, \catalog\Catalog $eCatalog, array $dates): Range {

		$eUser = $this->connect($this->getUserByEmail(self::EMAIL_ADMIN));

		$thrown = $this->replayRange('doCreate', 'POST', $eUser, $this->eStructure, $eShop, $eCatalog, array_map(fn(Date $eDate): int => $eDate['id'], $dates));
		$this->assertTrue($thrown instanceof \RedirectAction, 'association du décor : '.$this->describeThrown($thrown));

		return Range::model()
			->select(['id'])
			->whereShop($eShop)
			->whereCatalog($eCatalog)
			->get();

	}

	private function replayAssociated(string $name, Range $eRange, array $input): \Throwable {
		return $this->replayPage('shop/range', $name, 'POST', $this->connect($this->getUserByEmail(self::EMAIL_ADMIN)), ['id' => (string)$eRange['id']] + $input);
	}

	/** Les catalogues que sert une livraison, dans l'ordre de leur création : la colonne ne promet pas le sien. */
	private function getCatalogs(Date $eDate): array {

		$catalogs = DateLib::getById($eDate['id'])['catalogs'];
		sort($catalogs);

		return $catalogs;

	}

	private function getDepartment(Range $eRange): ?int {

		$eDepartment = Range::model()
			->whereId($eRange)
			->getValue('department');

		return $eDepartment->empty() ? NULL : $eDepartment['id'];

	}

	private function createDepartment(Shop $eShop): Department {

		$eDepartment = new Department([
			'shop' => $eShop,
			'name' => 'Rayon du décor '.uniqid(),
			'icon' => NULL,
		]);

		// Sans build() : il ne jugerait que le nom saisi et l'icône, laissée vide
		DepartmentLib::create($eDepartment);

		return $eDepartment;

	}

	private function checkLink(\user\User $eUser, Shop $eShop, Date $eDate, bool $expected, string $label): void {

		foreach(['dates', 'members'] as $tab) {

			$thrown = $this->replayPage('shop/index', '/ferme/{id}/boutique/{shop}', 'GET', $eUser, ['id' => (string)$this->eStructure['id'], 'shop' => (string)$eShop['id'], 'tab' => $tab]);

			if($thrown instanceof \ViewAction === FALSE) {
				$this->assertFail($label.', onglet '.$tab.' : '.$this->describeThrown($thrown));
				return;
			}

			// Le rejeu a rendu la main à la personne d'avant : l'écran se rend pour celle qui l'ouvre
			\user\ConnectionLib::setOnline($eUser);

			$eShopPage = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->eShop;
			$h = new ShopManageUi()->getSharedContent($this->eStructure, $eShopPage);

			$this->assertTrue(str_contains($h, ($tab === 'dates') ? 'id="shop-dates-decks"' : 'data-share-id='), $label.', onglet '.$tab.' : le contenu reste servi');
			$this->assertEquals($expected, str_contains($h, '/shop/range:create'), $label.', onglet '.$tab);

		}

		$h = new DateUi()->getStructures($this->eStructure, $eShopPage, $eDate, new \Collection(), new \Collection());

		$this->assertTrue(str_contains($h, encode($this->eStructure['name'])), $label.' : les producteurs de la livraison restent servis');
		$this->assertEquals($expected, str_contains($h, '/shop/range:create'), $label.', producteurs d\'une livraison');
		$this->assertFalse(str_contains($h, s("Il associe ses catalogues lui-même, depuis sa propre boutique.")), $label.' : sa structure est prise pour celle d\'un autre producteur');

	}

	private function checkRefused(\user\User $eUser, \structure\Structure $eStructure, Shop $eShop, \catalog\Catalog $eCatalog, string $label): void {

		foreach(['create' => 'GET', 'doCreate' => 'POST'] as $name => $method) {

			$thrown = $this->replayRange($name, $method, $eUser, $eStructure, $eShop, $eCatalog);
			$this->assertTrue($thrown instanceof \NotAllowedAction, $label.', '.$method.' : '.$this->describeThrown($thrown));

		}

		$this->assertEquals(0, Range::model()->whereShop($eShop)->count(), $label.' : aucun catalogue associé');

		// La page refuse avant l'élément, qui porte la règle : il se juge aussi seul
		$this->assertFalse($this->canCreate($eStructure, $eShop), $label.' : Range::canCreate()');

	}

	private function canCreate(\structure\Structure $eStructure, Shop $eShop): bool {
		return new Range(['shop' => $eShop, 'structure' => $eStructure])->canCreate();
	}

	private function replayRange(string $name, string $method, \user\User $eUser, \structure\Structure $eStructure, Shop $eShop, \catalog\Catalog $eCatalog, array $dates = []): \Throwable {

		return $this->replayPage('shop/range', $name, $method, $eUser, [
			'structure' => (string)$eStructure['id'],
			'shop' => (string)$eShop['id'],
			'catalog' => (string)$eCatalog['id'],
			'status' => Range::AUTO,
			'datesList' => $dates,
		]);

	}

	/** @return array{0: Shop, 1: Date, 2: \catalog\Catalog} */
	private function createJoined(): array {

		$eShop = $this->createShop('Boutique collective '.uniqid(), ['shared' => TRUE, 'hasPoint' => FALSE]);
		$this->joinAsProducer($eShop, $this->eStructure);

		$eDate = $this->createDate($eShop);

		// Les producteurs d'une livraison se lisent avec les catalogues qu'elle sert : aucun ici
		$eDate['cCatalog'] = new \Collection();

		return [$eShop, $eDate, $this->createCatalog()];

	}

	/**
	 * Une livraison ouverte aux commandes, livrée dans `$days` jours, ou une vente en continu quand `$days` est nul.
	 * Ses catalogues se donnent ici quand la page d'association ne la propose pas, passée ou en continu.
	 */
	private function createDate(Shop $eShop, ?int $days = 3, array $catalogs = []): Date {

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => ($days === NULL) ? NULL : new \DateTimeImmutable(\Clock::datetime())->modify('-1 day')->format('Y-m-d H:i:s'),
			'orderEndAt' => ($days === NULL) ? NULL : new \DateTimeImmutable(\Clock::datetime())->modify('+2 days')->format('Y-m-d H:i:s'),
			'deliveryDate' => ($days === NULL) ? NULL : new \DateTimeImmutable(\Clock::date())->modify($days.' days')->format('Y-m-d'),
			'points' => [],
			'catalogs' => $catalogs,
			'source' => 'date-catalog',
		]);

		// Sans build() : il jugerait les dates de commande et de livraison saisies, que le test fixe à des valeurs valides
		DateLib::create($eDate);

		return $eDate;

	}

	private function createCatalog(): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog([
			'structure' => $this->eStructure,
			'name' => 'Catalogue '.uniqid(),
			'type' => \catalog\Catalog::PRIVATE,
			'status' => \catalog\Catalog::ACTIVE,
		]);

		// Sans build() : il ne jugerait que le nom saisi
		\catalog\CatalogLib::create($eCatalog);

		return $eCatalog;

	}

	private function getUserByEmail(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	/** Les adhésions de la personne précédente resteraient en mémoire, et le droit se jugerait sur elles. */
	private function connect(\user\User $eUser): \user\User {

		\user\ConnectionLib::setOnline($eUser);
		\structure\MemberLib::clearCache();

		return $eUser;

	}

	/** Le rôle s'ouvre sur une copie, en mémoire : écrit en base, il entrerait dans le cache des rôles que partage la dev. */
	private function connectSeller(): \user\User {

		$eUser = $this->connect($this->getUserByEmail(self::EMAILS_MEMBER[0]));

		$eMember = $this->eStructure->getMember();
		$eMember['role'] = clone $eMember['role'];
		$eMember['role']['selling'] = TRUE;

		return $eUser;

	}

}
?>
