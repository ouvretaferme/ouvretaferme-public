<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Sur une livraison d'une boutique personnelle, seul un catalogue que l'écran propose s'ajoute : actif, et de la
 * clientèle de la livraison.
 *
 * Le geste ne bornait le catalogue posté qu'à la structure : un POST forgé ajoutait un catalogue professionnel à une
 * livraison aux particuliers, ou un catalogue supprimé, et la boutique en vendait les offres.
 *
 * Décor : une boutique personnelle de F2 et une livraison aux particuliers à venir, posées dans la transaction de
 * chaque méthode.
 *
 * Lancement : dev/test package=shop file=DateCatalogOffered
 */
class DateCatalogOfferedTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	const EMAIL_HOLDER = 'decor.f2.admin@example.org';

	private \user\User $eUserInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	public function init(): void {

		parent::init();

		$this->eUserInitial = \user\ConnectionLib::getOnline();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	public function testOnlyOfferedCatalogIsAdded(): void {

		$eDate = $this->createPersonalDate();

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(self::EMAIL_HOLDER)
			->get();

		$eCatalogPro = $this->createCatalog(\catalog\Catalog::PRO, \catalog\Catalog::ACTIVE);
		$eCatalogDeleted = $this->createCatalog(\catalog\Catalog::PRIVATE, \catalog\Catalog::DELETED);
		$eCatalogPrivate = $this->createCatalog(\catalog\Catalog::PRIVATE, \catalog\Catalog::ACTIVE);

		foreach([
			'catalogue professionnel' => $eCatalogPro,
			'catalogue supprimé' => $eCatalogDeleted,
		] as $label => $eCatalog) {

			$thrown = $this->replayCatalog($eUser, $eDate, $eCatalog);

			$this->assertFalse($thrown instanceof \ViewAction, $label.' : '.$this->describeThrown($thrown));
			$this->assertEquals([], DateLib::getById($eDate['id'])['catalogs'], $label.' : la livraison ne le sert pas');

		}

		$thrown = $this->replayCatalog($eUser, $eDate, $eCatalogPrivate);

		$this->assertTrue($thrown instanceof \ViewAction, 'catalogue aux particuliers : '.$this->describeThrown($thrown));
		$this->assertEquals([$eCatalogPrivate['id']], DateLib::getById($eDate['id'])['catalogs'], 'catalogue aux particuliers : la livraison le sert');

	}

	private function replayCatalog(\user\User $eUser, Date $eDate, \catalog\Catalog $eCatalog): \Throwable {

		return $this->replayPage('shop/date', 'doUpdateCatalog', 'POST', $eUser, [
			'date' => (string)$eDate['id'],
			'catalog' => (string)$eCatalog['id'],
			'status' => '1',
		]);

	}

	private function createPersonalDate(): Date {

		$eShop = $this->createShop('Boutique personnelle '.uniqid(), ['hasPoint' => FALSE]);

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => new \DateTimeImmutable(\Clock::datetime())->modify('-1 day')->format('Y-m-d H:i:s'),
			'orderEndAt' => new \DateTimeImmutable(\Clock::datetime())->modify('+2 days')->format('Y-m-d H:i:s'),
			'deliveryDate' => new \DateTimeImmutable(\Clock::date())->modify('+3 days')->format('Y-m-d'),
			'points' => [],
			'catalogs' => [],
			'source' => 'date-catalog',
		]);

		// Sans build() : il jugerait les dates de commande et de livraison saisies, que le test fixe à des valeurs valides
		DateLib::create($eDate);

		return $eDate;

	}

	private function createCatalog(string $type, string $status): \catalog\Catalog {

		$eCatalog = new \catalog\Catalog([
			'structure' => $this->eStructure,
			'name' => 'Catalogue '.uniqid(),
			'type' => $type,
			'status' => $status,
		]);

		// Sans build() : il ne jugerait que le nom saisi, et un catalogue supprimé n'a pas de formulaire
		\catalog\CatalogLib::create($eCatalog);

		return $eCatalog;

	}

}
?>
