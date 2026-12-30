<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Une réserve garde la dernière fiche supprimée qu'elle nomme, pour rester fermée (`ShopLib::dissociateCustomer()`). Son
 * formulaire la montre et la renvoie : enregistré sans y toucher, il laisse fermé ce qui l'était. Vaut pour la boutique,
 * l'offre et le moyen de règlement, qui se réservent aux mêmes clients et aux mêmes groupes.
 *
 * L'envoi est celui du formulaire rendu : ce que le champ porte, ni plus ni moins.
 *
 * Lancement : dev/test package=shop file=RestrictionDeleted
 */
class RestrictionDeletedTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	const LISTS = ['limitCustomers', 'limitGroups'];

	protected function getTransactionModel(): \ModuleModel {
		return new ShopModel();
	}

	public function testASavedFormKeepsTheRestriction(): void {

		foreach($this->getRestricted() as $screen => [$page, $id]) {

			foreach(['limitCustomers' => 'Client supprimé', 'limitGroups' => 'Groupe supprimé'] as $property => $name) {

				$case = $screen.', '.$property;
				$e = ($property === 'limitCustomers') ? $this->createCustomer() : $this->createGroup();

				$this->restrict($screen, $id, [$property => [$e['id']]]);
				$this->deleteFile($e);

				$this->assertEquals([$e['id']], $this->read($screen, $id)[$property], 'témoin : '.$case.', la fiche supprimée reste dans la réserve');

				[$posted, $html] = $this->renderLists($page, $id);

				$this->assertTrue(str_contains($html[$property], $name), $case.', le formulaire la montre');

				$fw = $this->send($screen, $id, $posted);

				$this->assertEquals([], $fw->get(), $case.', le formulaire s\'enregistre');
				$this->assertEquals(array_merge(array_fill_keys(self::LISTS, []), [$property => [$e['id']]]), $this->read($screen, $id), $case.', la réserve n\'a pas bougé');

				$this->assertEquals([], $this->send($screen, $id, array_fill_keys(self::LISTS, []))->get(), $case.', la corbeille vide la liste');
				$this->assertEquals(array_fill_keys(self::LISTS, []), $this->read($screen, $id), $case.', et lève la réserve');

				$fw = $this->send($screen, $id, [$property => [(string)$e['id']]] + array_fill_keys(self::LISTS, []));

				$this->assertEquals([$property.'.collection'], array_map(fn(array $fail) => explode('::', $fail[1])[1], $fw->get()), $case.', une fiche supprimée que la liste ne porte plus ne s\'y ajoute pas');

			}

		}

	}

	public function testAnotherCustomerJoinsTheDeletedOne(): void {

		$eShop = $this->createShop('Boutique du décor réservée');
		$eCustomerDeleted = $this->createCustomer();

		$this->restrict('boutique', $eShop['id'], ['limitCustomers' => [$eCustomerDeleted['id']]]);
		$this->deleteFile($eCustomerDeleted);

		$fw = $this->send('boutique', $eShop['id'], ['limitCustomers' => [(string)$eCustomerDeleted['id'], (string)$this->getCustomer()['id']], 'limitGroups' => []]);

		$this->assertEquals([], $fw->get());
		$this->assertEqualsUnordered([$eCustomerDeleted['id'], $this->getCustomer()['id']], $this->read('boutique', $eShop['id'])['limitCustomers'], 'le client ajouté rejoint la fiche supprimée');

	}

	/** Une boutique qui ne vend plus le catalogue ne s'écarte pas en silence : la liste vidée proposerait l'offre partout. */
	public function testAShopThatStoppedSellingTheCatalogIsRefused(): void {

		$eCatalog = new \catalog\Catalog(['structure' => $this->eStructure, 'name' => 'Catalogue réservé '.uniqid(), 'type' => \catalog\Catalog::PRIVATE, 'availability' => \catalog\Catalog::CUSTOM]);
		\catalog\CatalogLib::create($eCatalog);

		$eShop = $this->createShop('Boutique du décor sans le catalogue');

		foreach(['limitShops', 'excludeShops'] as $property) {

			$eOffer = $this->createProductOffer($this->createProduct('Produit réservé '.uniqid()));
			$eOffer->merge(['catalog' => $eCatalog, 'limitShops' => [], 'excludeShops' => [], $property => [$eShop['id']]]);

			$fw = new \FailWatch();
			$eOffer->build([$property], [$property => [(string)$eShop['id']]], new \PropertyList('update'));

			$this->assertEquals(['Offer::'.$property.'.collection'], array_column($fw->get(), 1), $property.', la seule boutique ne vend plus le catalogue');
			$this->assertTrue(is_string(\catalog\AlertUi::getError('Offer::'.$property.'.collection', [$eOffer])), $property.', le refus a son message');

			$fw = new \FailWatch();
			$eOffer->build([$property], [$property => []], new \PropertyList('update'));

			$this->assertEquals([], $fw->get(), $property.', la liste envoyée vide se vide');

		}

	}

	/** @return array<string, array{0: string, 1: int}> [écran => [page, id]] */
	private function getRestricted(): array {

		\payment\MethodLib::duplicateForStructure($this->eStructure);
		\payment\MethodLib::deleteCache($this->eStructure);

		return [
			'boutique' => ['shop/configuration', $this->createShop('Boutique du décor réservée')['id']],
			'offre' => ['catalog/offer', $this->createProductOffer($this->createProduct('Produit réservé '.uniqid()))['id']],
			'moyen de règlement' => ['payment/method', \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id']],
		];

	}

	private function createCustomer(): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Décor',
			'lastName' => 'Réservé '.uniqid(),
			'email' => '',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	private function createGroup(): \selling\CustomerGroup {

		$eCustomerGroup = new \selling\CustomerGroup([
			'structure' => $this->eStructure,
			'name' => 'Groupe réservé '.uniqid(),
			'type' => \selling\CustomerGroup::PRIVATE,
		]);

		\selling\CustomerGroupLib::create($eCustomerGroup);

		return \selling\CustomerGroupLib::getById($eCustomerGroup['id']);

	}

	private function deleteFile(\selling\Customer|\selling\CustomerGroup $e): void {

		$fw = new \FailWatch();

		if($e instanceof \selling\Customer) {
			\selling\CustomerLib::delete($e);
		} else {
			\selling\CustomerGroupLib::delete($e);
		}

		$this->assertEquals([], $fw->get(), 'témoin : la fiche se supprime');

	}

	private function restrict(string $screen, int $id, array $lists): void {
		$this->assertEquals([], $this->send($screen, $id, array_map(fn(array $list) => array_map(fn(int $id): string => (string)$id, $list), $lists) + array_fill_keys(self::LISTS, []))->get(), 'témoin : la réserve se pose');
	}

	/** Ce que `doUpdate` fait des deux listes. */
	private function send(string $screen, int $id, array $lists): \FailWatch {

		$e = $this->getRestrictedById($screen, $id);

		$fw = new \FailWatch();
		$l = new \PropertyList('update');

		$e->build(self::LISTS, $lists, $l);

		if($fw->ok()) {
			match($screen) {
				'boutique' => ShopLib::update($e, $l->getBuilt()),
				'offre' => \catalog\OfferLib::update($e, $l->getBuilt()),
				'moyen de règlement' => \payment\MethodLib::update($e, $l->getBuilt()),
			};
		}

		return $fw;

	}

	private function read(string $screen, int $id): array {
		return $this->getRestrictedById($screen, $id)->extracts(self::LISTS);
	}

	private function getRestrictedById(string $screen, int $id): Shop|\catalog\Offer|\payment\Method {

		return match($screen) {
			'boutique' => ShopLib::getById($id),
			'offre' => \catalog\OfferLib::getById($id),
			'moyen de règlement' => \payment\MethodLib::getById($id),
		};

	}

	/** @return array{0: array<string, string[]>, 1: array<string, string>} Ce que chaque liste du formulaire envoie, puis son HTML */
	private function renderLists(string $page, int $id): array {

		$action = $this->replayPage($page, 'update', 'GET', $this->getAdmin(), ['id' => $id]);

		$this->assertTrue($action instanceof \ViewAction, $page.' s\'ouvre ('.$this->describeThrown($action).')');

		$e = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->e;

		$posted = [];
		$html = [];

		foreach(self::LISTS as $property) {

			$html[$property] = new \util\FormUi()->dynamicField($e, $property);

			preg_match_all('/<input [^>]*name="'.$property.'\[\]"[^>]*>/', $html[$property], $inputs);
			$posted[$property] = array_map(fn(string $input) => preg_match('/value="(\d+)"/', $input, $matches) ? $matches[1] : NULL, $inputs[0]);

		}

		return [$posted, $html];

	}

	private function assertEqualsUnordered(array $expected, array $value, string $message): void {

		sort($expected);
		sort($value);

		$this->assertEquals($expected, $value, $message);

	}

}
?>
