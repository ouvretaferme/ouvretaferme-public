<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/CardProviderFixture.php';

/**
 * Le droit de chaque écriture des abonnements, jouée par la page qui la reçoit. Qui administre la structure les joue toutes.
 * Qui vend sans administrer ne joue que celles d'une livraison (`Delivery::canWrite()`). Un membre dont le rôle ne porte pas
 * les ventes n'en joue aucune, l'administrateur d'une autre structure non plus.
 *
 * L'écran ne montre pas à un compte un bouton que son droit refuse : seul l'envoi, posté sans lui, éprouve le refus.
 *
 * Les routes se lisent sur les pages une fois déclarées (`PageReplayFixture::getPageRoutes()`) : une écriture ajoutée à
 * ces pages se range dans une des deux listes, ou `testRoutes()` échoue.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=WriteRights
 */
class WriteRightsTest extends PassFixtureTest {

	use \structure\PageReplayFixture;

	const TODAY = '2026-11-29';

	const PAGES = ['payment', 'delivery', 'index', 'offer', 'pass'];

	// L'échéance avant l'abonnement, dont la résiliation efface les échéances
	const ADMIN = [
		'pass/payment:doRemind',
		'structure/feature:doUpdateContracts',
		'pass/offer:doActivate',
		'pass/offer:doCreate',
		'pass/offer:doUpdate',
		'pass/offer:doUpdateStatus',
		'pass/offer:doUpdateSales',
		'pass/offer:queryProduct',
		'pass/offer:addProduct',
		'pass/offer:doUpdateKey',
		'pass/offer:doDeleteKey',
		'pass/pass:doCreate',
		'pass/pass:doCreateCollection',
		'pass/pass:payments',
		'pass/pass:doRequestCard',
		'pass/pass:doStopCard',
		'pass/pass:doCancel',
		'pass/pass:doRefund',
		'pass/delivery:doCloseDate',
		'pass/delivery:doReopenDate',
		'pass/delivery:cancelCollection',
		'pass/delivery:doUpdateCanceledCollection',
		'pass/delivery:doCancel',
	];

	const SELLER = [
		'pass/delivery:doCreateSales',
		'pass/delivery:doUpdateDeliveredCollection',
		'pass/delivery:doUpdatePreparedCollection',
		'pass/delivery:doUpdateConfirmedCollection',
		'pass/delivery:undoCollection',
		'pass/delivery:doDoneSale',
		'pass/delivery:doDone',
		'pass/delivery:doUndo',
		'pass/delivery:doMove',
		'pass/delivery:doUpdateDate',
	];

	// Sans l'offre postée, ces deux routes servent la création d'une offre et passent par une autre garde
	const CREATIONS = ['pass/offer:queryProduct', 'pass/offer:addProduct'];

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->setAdminOnline();
		$this->setClock(self::TODAY);

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\MemberLib::clearCache();

		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	public function testRoutes(): void {

		$routes = [];

		foreach($this->getPageRoutes(array_map(fn(string $page) => 'commercialisation/pass/page/'.$page.'.p.php', self::PAGES)) as $route) {

			if(in_array('POST', (array)$route['methods'], TRUE) and $route['type'] !== 'remote') {
				$routes[] = $route['request'].':'.$route['name'];
			}

		}

		$expected = array_values(array_filter([...self::ADMIN, ...self::SELLER], fn(string $route) => str_starts_with($route, 'pass/')));

		sort($routes);
		sort($expected);

		$this->assertEquals($expected, $routes, 'chaque écriture est rangée sous son droit');

	}

	public function testSeller(): void {

		$calls = $this->getCalls();

		$this->runAsSeller(function() use($calls): void {

			$this->assertDecorPresent($this->eStructure->canWriteSelling() and $this->eStructure->canManage() === FALSE, 'il vend sans administrer');
			$this->assertRefused(self::ADMIN, $calls);

		});

		$this->runAsSeller(fn() => $this->assertAllowed(self::SELLER, $calls));

	}

	public function testMemberWithoutSelling(): void {

		$eRole = \structure\Role::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereAdmin(FALSE)
			->whereSelling(FALSE)
			->wherePlanning(\structure\Role::LIMITED)
			->get();

		$this->assertDecorPresent($eRole->notEmpty(), 'la structure a un rôle sans les ventes');

		$calls = $this->getCalls();

		$this->runAsRole($eRole, function() use($calls): void {

			$this->assertDecorPresent($this->eStructure->canRead() and $this->eStructure->canSelling() === FALSE, 'il est membre et ne lit pas les ventes');
			$this->assertRefused([...self::ADMIN, ...self::SELLER], $calls);

		});

	}

	public function testOtherStructure(): void {

		$calls = $this->getCalls();
		$eUser = \user\User::model()->select(\user\User::getSelection())->whereEmail('decor.f2.admin@example.org')->get();

		\user\ConnectionLib::setOnline($eUser);
		\structure\MemberLib::clearCache();

		$this->assertDecorPresent(new \structure\Structure(['id' => \structure\FixtureLib::F2])->canManage() and $this->eStructure->isMember() === FALSE, 'il administre l\'autre structure, et n\'est pas de celle-ci');
		$this->assertRefused([...self::ADMIN, ...self::SELLER], $calls);

	}

	// Témoin : les mêmes envois passent leur garde pour qui administre
	public function testAdministrator(): void {
		$this->assertAllowed([...self::SELLER, ...self::ADMIN], $this->getCalls());
	}

	/** Chaque envoi est refusé sur le droit, et rien ne change. */
	private function assertRefused(array $routes, array $calls): void {

		$before = $this->readState();

		foreach($routes as $route) {

			foreach($calls[$route] as $case => $input) {
				$this->assertEquals(\NotAllowedAction::class, $this->post($route, $input)::class, $route.$case);
			}

		}

		$this->assertTrue($this->readState() === $before, 'rien n\'est écrit');

	}

	/** Chaque envoi passe sa garde, quoi que l'état lui réponde ensuite. */
	private function assertAllowed(array $routes, array $calls): void {

		foreach($routes as $route) {

			foreach($calls[$route] as $case => $input) {

				$action = $this->post($route, $input);

				$this->assertFalse($action instanceof \NotAllowedAction or $action instanceof \NotExistsAction, 'témoin : '.$route.$case.' : '.$action::class);

			}

		}

	}

	private function post(string $route, array $input): \Action {

		[$page, $name] = explode(':', $route);

		\structure\MemberLib::clearCache();

		return $this->runOpen(fn() => $this->runPage($page, $name, 'POST', $input));

	}

	/** Ce que les envois écriraient : la fonctionnalité, les offres, les abonnements, leurs échéances, livraisons et ventes. */
	private function readState(): array {

		$rows = [];

		foreach([\structure\Feature::class, Offer::class, Pass::class, Payment::class, Delivery::class, \selling\Sale::class] as $module) {

			$rows[$module] = print_r($module::model()
				->select($module::model()->getProperties())
				->whereStructure($this->eStructure)
				->sort('id')
				->getCollection(), TRUE);

		}

		return $rows;

	}

	/**
	 * Ce que chaque écriture poste, sur l'offre, l'abonnement en trois échéances et ses deux premières livraisons, dont la
	 * première a sa vente.
	 *
	 * @return array<string, array<string, array>> Par route, ses envois
	 */
	private function getCalls(): array {

		$this->setContracts();

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		[$eDelivery, $eDeliveryNext] = array_values($this->getDeliveries($ePass)->getArrayCopy());

		$this->assertDecorPresent($this->runOpen(fn() => DeliveryLib::createSales($this->eStructure, $eDelivery['date'])) === 1, 'la vente de la première livraison');

		$structure = ['structure' => (string)$this->eStructure['id']];
		$offer = ['offer' => (string)$ePass['offer']['id']];
		$dates = $structure + [
			'deliveries' => [$eDelivery['date'] => DeliveryLib::encodeIds([$eDelivery['id']])],
			'from' => \selling\Sale::CONFIRMED,
		];

		$ids = [
			'offer' => $ePass['offer']['id'],
			'pass' => $ePass['id'],
			'payment' => PaymentLib::getByPass($ePass)->first()['id'],
			'delivery' => $eDeliveryNext['id'],
		];

		$inputs = [
			'structure/feature:doUpdateContracts' => ['id' => (string)\structure\FeatureLib::readByStructure($this->eStructure)['id'], 'value' => '1'],
			'pass/offer:doActivate' => $structure,
			'pass/offer:doCreate' => $structure,
			'pass/offer:doUpdateStatus' => ['status' => Offer::ARCHIVED],
			'pass/offer:doUpdateSales' => ['sales' => Offer::CLOSED],
			'pass/offer:addProduct' => ['product' => (string)$this->getProduct()['id']],
			'pass/pass:doCreate' => $offer,
			'pass/pass:doCreateCollection' => $offer,
			'pass/pass:payments' => $offer,
			'pass/delivery:doCloseDate' => $structure + $offer + ['date' => $eDeliveryNext['date']],
			'pass/delivery:doReopenDate' => $structure + $offer + ['date' => $eDeliveryNext['date']],
			'pass/delivery:doCreateSales' => $structure + ['date' => $eDeliveryNext['date']],
			'pass/delivery:doDoneSale' => ['sale' => (string)DeliveryLib::getById($eDelivery['id'])['sale']['id']],
			'pass/delivery:doMove' => ['date' => $eDelivery['date']],
			'pass/delivery:doUpdateDate' => ['date' => $eDelivery['date']],
		];

		foreach(['cancelCollection', 'doUpdateCanceledCollection', 'doUpdateDeliveredCollection', 'doUpdatePreparedCollection', 'doUpdateConfirmedCollection', 'undoCollection'] as $name) {
			$inputs['pass/delivery:'.$name] = $dates;
		}

		$calls = [];

		foreach([...self::ADMIN, ...self::SELLER] as $route) {

			$input = $inputs[$route] ?? [];
			$page = basename(strstr($route, ':', TRUE));

			// Les routes qui postent la structure, l'offre ou la vente ne lisent pas `id`
			if(isset($ids[$page]) and array_intersect(['structure', 'offer', 'sale'], array_keys($input)) === []) {
				$input['id'] = (string)$ids[$page];
			}

			$calls[$route] = ['' => $input];

			if(in_array($route, self::CREATIONS, TRUE)) {
				$calls[$route][' (création)'] = $structure + array_diff_key($input, ['id' => TRUE]);
			}

		}

		return $calls;

	}

}
?>
