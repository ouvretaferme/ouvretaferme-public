<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'e-mail d'une commande garde l'adresse de la boutique et le numéro de la livraison. Une boutique renommée depuis rouvre
 * la même page à sa nouvelle adresse, et une livraison supprimée ramène à la boutique. Un geste posté, dont le corps se
 * perdrait, reste refusé.
 *
 * Lancement : dev/test package=shop file=ShopRenamed
 */
class ShopRenamedTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	/** Les pages de commande qui s'ouvrent par une adresse. */
	const PAGES = ['confirmation', 'panier', 'paiement', 'carte'];

	protected function getTransactionModel(): \ModuleModel {
		return new ShopModel();
	}

	public function testARenamedShopKeepsItsOrderPages(): void {

		$eShop = $this->createShop('Boutique du décor renommée');
		$eDate = $this->createDate($eShop);
		$fqnBefore = $eShop['fqn'];

		$eShop = $this->rename($eShop);

		$this->assertTrue($eShop['fqn'] !== $fqnBefore, 'témoin : la boutique a changé d\'adresse');

		foreach(self::PAGES as $page) {

			$action = $this->open($fqnBefore, $eDate['id'], $page, '?reference=zz%2Fab%3D');

			$this->assertTrue($action instanceof \PermanentRedirectAction, $page.' : l\'ancienne adresse redirige ('.$this->describeThrown($action).')');
			$this->assertEquals(ShopUi::dateUrl($eShop, $eDate, $page).'?reference=zz%2Fab%3D', $this->getUrl($action), $page.' : la même page, avec sa commande');

		}

		$action = $this->open($fqnBefore, $eDate['id'], 'confirmation', '', '/adresse-inattendue');

		$this->assertEquals(ShopUi::url($eShop), $this->getUrl($action), 'une adresse qui ne se lit pas mène à la boutique');

		$action = $this->post($fqnBefore, $eDate['id'], ':getBasket');

		$this->assertTrue($action instanceof \NotExistsAction, 'un geste posté reste refusé ('.$this->describeThrown($action).')');

	}

	public function testADeletedDateLeadsToTheShop(): void {

		$eShop = $this->createShop('Boutique du décor sans livraison');
		$eDate = $this->createDate($eShop);

		$this->assertFalse($this->getUrl($this->open($eShop['fqn'], $eDate['id'], 'confirmation')) === ShopUi::url($eShop), 'témoin : la page d\'une livraison qui existe ne ramène pas à la boutique');

		DateLib::delete($eDate);

		foreach(self::PAGES as $page) {

			$action = $this->open($eShop['fqn'], $eDate['id'], $page);

			$this->assertEquals(ShopUi::url($eShop), $this->getUrl($action), $page.' : la livraison supprimée ramène à la boutique ('.$this->describeThrown($action).')');
			$this->assertEquals('HTTP/1.1 302 Found', ($action instanceof \RedirectAction) ? new \ReflectionProperty(\RedirectAction::class, 'httpStatus')->getValue($action) : NULL, $page.' : sans que le navigateur le retienne');

		}

		$action = $this->post($eShop['fqn'], $eDate['id'], ':getBasket');

		$this->assertTrue($action instanceof \NotExistsAction, 'un geste posté reste refusé ('.$this->describeThrown($action).')');

	}

	public function testAnotherShopStaysClosed(): void {

		$eShop = $this->createShop('Boutique du décor');
		$eDateOther = $this->createDate($this->createShop('Autre boutique du décor'));

		foreach(self::PAGES as $page) {

			$action = $this->open($eShop['fqn'], $eDateOther['id'], $page);
			$this->assertTrue($action instanceof \NotExpectedAction, $page.' : la livraison d\'une autre boutique est refusée ('.$this->describeThrown($action).')');

			$action = $this->open('zz-adresse-jamais-prise', $eDateOther['id'], $page);
			$this->assertTrue($action instanceof \NotExistsAction, $page.' : une adresse inconnue reste introuvable ('.$this->describeThrown($action).')');

		}

	}

	private function rename(Shop $eShop): Shop {

		$eShop = ShopLib::getById($eShop['id']);

		$fw = new \FailWatch();
		$l = new \PropertyList('update');

		$eShop->build(['fqn'], ['fqn' => 'decor-renomme-'.uniqid()], $l);

		$this->assertEquals([], $fw->get(), 'témoin : la nouvelle adresse est acceptée');

		ShopLib::update($eShop, $l->getBuilt());

		return ShopLib::getById($eShop['id']);

	}

	private function createDate(Shop $eShop): Date {

		$eDate = new Date([
			'structure' => $this->eStructure,
			'shop' => $eShop,
			'type' => $eShop['type'],
			'deliveryDate' => date('Y-m-d', \Clock::shift('NOW + 5 DAY')),
			'orderStartAt' => date('Y-m-d H:i:s', \Clock::shift('NOW - 1 DAY')),
			'orderEndAt' => date('Y-m-d H:i:s', \Clock::shift('NOW + 3 DAY')),
			'status' => Date::ACTIVE,
			'source' => 'date-catalog',
			'catalogs' => [],
			'points' => [],
		]);

		DateLib::create($eDate);

		return DateLib::getById($eDate['id']);

	}

	private function open(string $fqn, int $date, string $page, string $arguments = '', ?string $request = NULL): \Throwable {

		return $this->replayPage('shop/public/'.$fqn.'/'.$date.'/'.$page, NULL, 'GET', $this->getAdmin(), [], address: ['fqn' => $fqn, 'date' => (string)$date], server: [
			'REQUEST_URI' => $request ?? '/'.$fqn.'/'.$date.'/'.$page.$arguments,
		]);

	}

	private function post(string $fqn, int $date, string $page): \Throwable {
		return $this->replayPage('shop/public/'.$fqn.'/'.$date.'/'.$page, NULL, 'POST', $this->getAdmin(), [], address: ['fqn' => $fqn, 'date' => (string)$date]);
	}

	private function getUrl(\Throwable $action): ?string {

		return match($action::class) {
			\RedirectAction::class => new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action),
			\PermanentRedirectAction::class => new \ReflectionProperty(\PermanentRedirectAction::class, 'url')->getValue($action),
			default => NULL,
		};

	}

}
?>
