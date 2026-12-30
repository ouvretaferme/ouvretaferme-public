<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le mode de livraison d'une commande de boutique : l'API le rend et le modifie sous le seul nom `shopPoint`
 * (`PUT sale/{id}`), l'écran de la vente le modifie sous `shopPointPermissive` (`selling/sale:doUpdate`).
 *
 * Une vente lue se renvoie telle quelle. Un mode changé suit la règle de l'écran : il est à la structure qui tient la
 * boutique et en service, et l'adresse de livraison le suit : aucune pour un point de retrait, et pour un domicile celle du
 * compte du client, sauf si une autre est envoyée avec le mode. Sans livraison à domicile, elle ne suit
 * pas la commande chez un autre client.
 *
 * Lancement : dev/test package=selling file=SaleShopPointApi
 */
class SaleShopPointApiTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	private const ADDRESS_PROPERTIES = ['deliveryStreet1', 'deliveryStreet2', 'deliveryPostcode', 'deliveryCity', 'deliveryCountry'];
	private const ADDRESS_NONE = [NULL, NULL, NULL, NULL, NULL];

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	private function createPoint(string $type, \structure\Structure $eStructure = new \structure\Structure()): \shop\Point {

		$ePoint = new \shop\Point([
			'structure' => $eStructure->empty() ? $this->eStructure : $eStructure,
			'name' => 'Point de la vente '.uniqid(),
			'type' => $type,
			'mode' => ($type === \shop\Point::HOME) ? \shop\Point::TOUR : NULL,
			'status' => \shop\Point::ACTIVE,
		]);

		// Sans build() : il jugerait le lieu et les créneaux que saisit le gérant
		$this->inStructure($ePoint['structure'], fn() => \shop\PointLib::create($ePoint));

		return $ePoint;

	}

	/** Une boutique collective tenue par la seconde structure du décor. */
	private function createShopSharedOther(\structure\Structure $eStructure): \shop\Shop {

		$this->setAdminOnline();

		$eShop = new \shop\Shop([
			'structure' => $eStructure,
			'shared' => TRUE,
			'name' => 'Boutique collective '.uniqid(),
			'fqn' => 'sale-shop-point-'.uniqid(),
			'type' => \shop\Shop::PRIVATE,
			'hasPoint' => TRUE,
		]);

		$this->inStructure($eStructure, fn() => \shop\ShopLib::create($eShop));

		return $eShop;

	}

	/**
	 * Une commande confirmée de la structure du test, livrée à `$ePoint`. Livrée à domicile, elle porte une adresse que le
	 * client n'a pas sur son compte. Rend son identifiant.
	 */
	private function createOrder(\shop\Point $ePoint, \shop\Shop $eShop = new \shop\Shop()): int {

		if($eShop->empty()) {
			$eShop = $this->getShop();
		}

		$address = ($ePoint->notEmpty() and $ePoint['type'] === \shop\Point::HOME) ? [
			'deliveryStreet1' => '1 rue de la vente',
			'deliveryPostcode' => '63000',
			'deliveryCity' => 'Clermont-Ferrand',
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		] : [];

		return $this->createSale(properties: $address + [
			'preparationStatus' => Sale::CONFIRMED,
			'shop' => $eShop,
			'shopShared' => $eShop['shared'],
			'shopPoint' => $ePoint,
		])['id'];

	}

	private function readSale(int $sale): array {

		$response = $this->callApi('GET', 'sale/{id}', get: ['id' => $sale]);

		$this->assertEquals(200, $response['status'], 'la vente se lit');

		return $response['body'];

	}

	private function updateSale(int $sale, array $body): array {
		return $this->callApi('PUT', 'sale/{id}', body: $body, get: ['id' => $sale]);
	}

	/** L'adresse de livraison de la vente, dans l'ordre de `ADDRESS_PROPERTIES`, le pays par son identifiant. */
	private function readAddress(int $sale): array {

		$body = $this->readSale($sale);

		return array_map(fn(string $property) => $body[$property], self::ADDRESS_PROPERTIES);

	}

	/** Le client du décor a une adresse de livraison sur son compte, celle que reçoit une vente livrée à domicile. */
	private function poseUserAddress(): array {

		$eUser = $this->getUser();
		$eCountry = \user\CountryLib::getByCode('FR');

		$eUser->merge([
			'deliveryStreet1' => '2 rue du client',
			'deliveryStreet2' => NULL,
			'deliveryPostcode' => '69000',
			'deliveryCity' => 'Lyon',
			'deliveryCountry' => $eCountry,
		]);

		\user\UserLib::update($eUser, self::ADDRESS_PROPERTIES);

		return ['2 rue du client', NULL, '69000', 'Lyon', $eCountry['id']];

	}

	/** Une adresse que le client n'a pas sur son compte, sous les noms de l'API et dans l'ordre de `ADDRESS_PROPERTIES`. */
	private function getAddressSent(): array {
		return array_combine(self::ADDRESS_PROPERTIES, ['9 rue envoyée', NULL, '35000', 'Rennes', \user\CountryLib::getByCode('FR')['id']]);
	}

	/** Une commande sans mode de livraison, avec une adresse que le producteur y a enregistrée. */
	private function createOrderWithAddress(): int {

		$sale = $this->createOrder(new \shop\Point());

		$this->assertEquals([200, array_values($this->getAddressSent())], [$this->updateSale($sale, $this->getAddressSent() + $this->readSale($sale))['status'], $this->readAddress($sale)], 'précondition : la commande sans mode porte une adresse');

		return $sale;

	}

	/**
	 * Une commande à domicile dont le client a choisi ensuite un point de retrait en boutique, ce qui y laisse l'ancienne
	 * adresse sans l'afficher (`\shop\SaleLib::buildReference()`).
	 */
	private function createOrderMovedToPlace(\shop\Point $ePointHome): int {

		$sale = $this->createOrder($ePointHome);

		Sale::model()->update(new Sale(['id' => $sale]), ['shopPoint' => $this->createPoint(\shop\Point::PLACE)]);

		$this->assertEquals('1 rue de la vente', $this->readAddress($sale)[0], 'précondition : la commande au retrait porte encore son ancienne adresse');

		return $sale;

	}

	private function getAddressOther(): array {
		return array_combine(self::ADDRESS_PROPERTIES, ['3 rue du nouveau client', NULL, '59000', 'Lille', \user\CountryLib::getByCode('FR')['id']]);
	}

	/** Le compte d'un second client, livré à `getAddressOther()`. */
	private function createUserOther(): \user\User {

		$eUser = new \user\User([
			'type' => \user\User::PRIVATE, 'firstName' => 'Autre', 'lastName' => 'Client', 'email' => 'sale-shop-point-'.uniqid().'@example.org',
			'visibility' => \user\User::PRIVATE, 'roleCustomer' => TRUE,
		]);

		// Sans build(), qui jugerait la saisie d'une inscription
		\user\UserLib::create($eUser);

		$eUser = \user\UserLib::getById($eUser['id']);
		$eUser->merge(['deliveryCountry' => \user\CountryLib::getByCode('FR')] + $this->getAddressOther());

		\user\UserLib::update($eUser, self::ADDRESS_PROPERTIES);

		return $eUser;

	}

	/** Un second client de la structure, sans compte quand `$eUser` est vide. */
	private function createCustomerOther(\user\User $eUser): Customer {

		$eCountry = \user\CountryLib::getByCode('FR');

		$eCustomer = new Customer([
			'structure' => $this->eStructure, 'type' => Customer::PRIVATE, 'destination' => Customer::INDIVIDUAL, 'user' => $eUser,
			'firstName' => 'Autre', 'lastName' => 'Client '.uniqid(), 'invoiceCountry' => $eCountry, 'deliveryCountry' => $eCountry,
		]);

		// Sans build(), qui jugerait la saisie de la fiche
		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	private function updateCustomerByApi(int $sale, Customer $eCustomer): void {
		$this->assertEquals(200, $this->callApi('PATCH', 'sale/{id}/customer', body: ['customer' => $eCustomer['id']], get: ['id' => $sale])['status'], 'API : le client est enregistré');
	}

	private function replayCustomer(int $sale, Customer $eCustomer): void {

		\user\ConnectionLib::setOnline($this->getAdmin());

		$action = $this->replayPost('selling/sale:doUpdateCustomer', ['id' => $sale, 'customer' => (string)$eCustomer['id']]);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'l\'écran enregistre le client');

	}

	/** L'administrateur choisit un mode de livraison à l'écran. `$address` n'est posté que si le formulaire le montre. */
	private function replayScreen(int $sale, \shop\Point $ePoint, array $address = []): void {

		\user\ConnectionLib::setOnline($this->getAdmin());

		$action = $this->replayPost('selling/sale:doUpdate', array_map(fn(mixed $value) => (string)$value, $address) + [
			'id' => $sale, 'comment' => '', 'deliveredAt' => \Clock::date(), 'discountPercent' => '0', 'discountValue' => '0', 'shipping' => '', 'shippingVatRate' => '',
			'shopPointPermissive' => $ePoint->empty() ? '' : (string)$ePoint['id']
		]);

		$this->assertEquals(\ReloadAction::class, get_class($action), 'l\'écran enregistre le mode de livraison');

	}

	/** Le geste du signalement : une commande lue, sa date changée, renvoyée entière. Rien d'autre ne bouge. */
	public function testReadSaleIsSentBackAsIs(): void {

		$ePointDeleted = $this->createPoint(\shop\Point::PLACE);

		$sales = [
			'un point de retrait' => $this->createOrder($this->createPoint(\shop\Point::PLACE)),
			'une livraison à domicile' => $this->createOrder($this->createPoint(\shop\Point::HOME)),
			'un point supprimé depuis' => $this->createOrder($ePointDeleted),
			'aucun mode de livraison' => $this->createOrder(new \shop\Point()),
		];

		\shop\Point::model()->update($ePointDeleted, ['status' => \shop\Point::DELETED]);

		$date = date('Y-m-d', strtotime('+ 3 days'));

		foreach($sales as $label => $sale) {

			$read = $this->readSale($sale);
			$this->assertTrue($read['deliveredAt'] !== $date, 'témoin, '.$label.' : la date envoyée est neuve');

			$response = $this->updateSale($sale, ['deliveredAt' => $date] + $read);

			$this->assertEquals([200, []], [$response['status'], array_column($response['body'], 'code')], $label.' : la commande renvoyée est acceptée');

			$after = $this->readSale($sale);

			// L'historique gagne une ligne à chaque modification
			unset($read['events'], $after['events']);

			$this->assertEquals(['deliveredAt' => $date] + $read, ['deliveredAt' => $after['deliveredAt']] + $after, $label.' : seule la date a changé');

		}

	}

	/** Un mode changé emporte l'adresse, comme à l'écran : celle du client pour un domicile, aucune pour un point de retrait. */
	public function testPointChangedMovesTheAddress(): void {

		$address = $this->poseUserAddress();

		$ePointPlace = $this->createPoint(\shop\Point::PLACE);
		$ePointHome = $this->createPoint(\shop\Point::HOME);

		$sale = $this->createOrder($ePointPlace);

		$update = function(?int $point) use($sale): array {

			$response = $this->updateSale($sale, ['properties' => ['shopPoint'], 'shopPoint' => $point]);

			return [$response['status'], Sale::model()->select(['shopPoint'])->whereId($sale)->get()['shopPoint']['id'] ?? NULL, $this->readAddress($sale)];

		};

		$this->assertEquals([200, $ePointHome['id'], $address], $update($ePointHome['id']), 'à domicile, la vente prend l\'adresse du client');
		$this->assertEquals([200, $ePointPlace['id'], self::ADDRESS_NONE], $update($ePointPlace['id']), 'à un point de retrait, elle n\'a plus d\'adresse');
		$this->assertEquals([200, NULL, self::ADDRESS_NONE], $update(NULL), 'null retire le mode de livraison');
		$this->assertEquals([200, $ePointHome['id'], $address], $update($ePointHome['id']), 'une vente sans mode de livraison en reçoit un, avec l\'adresse du client');

	}

	/** Une commande sans mode passe à domicile avec l'adresse envoyée dans le même appel, que le compte en ait une ou non. */
	public function testAddressSentWithHomeIsKept(): void {

		$ePointHome = $this->createPoint(\shop\Point::HOME);
		$sent = $this->getAddressSent();

		foreach(['compte sans adresse' => FALSE, 'compte avec une autre adresse' => TRUE] as $label => $hasAddress) {

			if($hasAddress) {
				$this->poseUserAddress();
			} else {
				$this->assertFalse($this->getUser()->hasDeliveryAddress(), 'précondition : le client du décor n\'a pas d\'adresse sur son compte');
			}

			$sale = $this->createOrder(new \shop\Point());

			$this->assertEquals([200, array_values($sent)], [$this->updateSale($sale, ['shopPoint' => $ePointHome['id']] + $sent + $this->readSale($sale))['status'], $this->readAddress($sale)], $label.' : la commande garde l\'adresse envoyée');
			$this->assertEquals($ePointHome['id'], $this->readSale($sale)['shopPoint'], $label.' : et sa livraison à domicile');

		}

	}

	/** Une partie d'adresse envoyée avec le mode complète celle de la commande, et l'ensemble est gardé. */
	public function testAddressPartSentWithHomeIsKept(): void {

		$this->poseUserAddress();

		$sale = $this->createOrder(new \shop\Point());
		$sent = $this->getAddressSent();

		$this->assertEquals(200, $this->updateSale($sale, $sent + $this->readSale($sale))['status'], 'précondition : la commande sans mode reçoit une adresse');
		$this->assertEquals(200, $this->updateSale($sale, ['properties' => ['shopPoint', 'deliveryStreet1'], 'shopPoint' => $this->createPoint(\shop\Point::HOME)['id'], 'deliveryStreet1' => '11 rue corrigée'])['status'], 'elle passe à domicile avec une autre rue');
		$this->assertEquals(array_values(['deliveryStreet1' => '11 rue corrigée'] + $sent), $this->readAddress($sale), 'et garde la rue envoyée');

	}

	/**
	 * Le client a commandé à domicile, puis choisi un point de retrait en boutique et changé l'adresse de son compte. Le producteur la repasse à domicile, à
	 * l'écran comme par l'API : l'ancienne adresse, que rien ne lui montre, ne sert plus.
	 */
	public function testOldAddressOfAPlaceIsReplaced(): void {

		$address = $this->poseUserAddress();

		$ePointHome = $this->createPoint(\shop\Point::HOME);

		$update = [
			'API' => fn(int $sale) => $this->assertEquals(200, $this->updateSale($sale, ['properties' => ['shopPoint'], 'shopPoint' => $ePointHome['id']])['status'], 'API : le mode est enregistré'),
			'écran' => fn(int $sale) => $this->replayScreen($sale, $ePointHome),
		];

		foreach($update as $label => $callback) {

			$sale = $this->createOrderMovedToPlace($ePointHome);

			$callback($sale);

			$this->assertEquals([$ePointHome['id'], $address], [$this->readSale($sale)['shopPoint'], $this->readAddress($sale)], $label.' : la commande prend l\'adresse du compte');

		}

	}

	/** Dans une boutique collective, où aucune adresse ne se saisit, un mode retiré puis rendu ramène celle du compte. */
	public function testOldAddressOfASharedShopIsReplaced(): void {

		$address = $this->poseUserAddress();

		$eStructureShop = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$ePointHome = $this->createPoint(\shop\Point::HOME, $eStructureShop);

		$sale = $this->createOrder($ePointHome, $this->createShopSharedOther($eStructureShop));

		$update = fn(?int $point) => $this->updateSale($sale, ['properties' => ['shopPoint'], 'shopPoint' => $point])['status'];

		$this->assertEquals(200, $update(NULL), 'le mode de livraison est retiré');
		$this->assertEquals([NULL, '1 rue de la vente'], [$this->readSale($sale)['shopPoint'], $this->readAddress($sale)[0]], 'précondition : la commande sans mode porte encore son ancienne adresse');

		$this->assertEquals([200, $address], [$update($ePointHome['id']), $this->readAddress($sale)], 'à domicile, elle prend l\'adresse du compte');

	}

	/** Un pays envoyé seul n'est pas une adresse : celle du compte remplace l'ancienne, que la commande porte encore. */
	public function testCountryAloneDoesNotKeepTheOldAddress(): void {

		$address = $this->poseUserAddress();

		$sale = $this->createOrderWithAddress();

		$body = ['properties' => ['shopPoint', 'deliveryCountry'], 'shopPoint' => $this->createPoint(\shop\Point::HOME)['id'], 'deliveryCountry' => \user\CountryLib::getByCode('BE')['id']];

		$this->assertEquals([200, $address], [$this->updateSale($sale, $body)['status'], $this->readAddress($sale)], 'la commande prend l\'adresse du compte');

	}

	/**
	 * Une commande sans mode change de client, à l'écran ou par l'API, puis passe à domicile. L'adresse que le formulaire
	 * montre et que l'API rend repart avec le mode : celle de l'ancien client n'y est plus, et le nouveau reçoit la sienne.
	 */
	public function testAddressOfTheFormerCustomerIsRemoved(): void {

		$ePointHome = $this->createPoint(\shop\Point::HOME);

		$eUser = $this->createUserOther();
		$eCustomer = $this->createCustomerOther($eUser);

		$gestures = [
			'API' => [
				fn(int $sale) => $this->updateCustomerByApi($sale, $eCustomer),
				fn(int $sale) => $this->assertEquals(200, $this->updateSale($sale, ['shopPoint' => $ePointHome['id']] + $this->readSale($sale))['status'], 'API : la commande renvoyée entière passe à domicile'),
			],
			'écran' => [
				fn(int $sale) => $this->replayCustomer($sale, $eCustomer),
				fn(int $sale) => $this->replayScreen($sale, $ePointHome, array_combine(self::ADDRESS_PROPERTIES, $this->readAddress($sale))),
			],
		];

		foreach($gestures as $label => [$updateCustomer, $updatePoint]) {

			$sale = $this->createOrderWithAddress();

			$updateCustomer($sale);

			$this->assertEquals([$eCustomer['id'], self::ADDRESS_NONE], [$this->readSale($sale)['customer'], $this->readAddress($sale)], $label.' : la commande est au nouveau client, sans l\'adresse de l\'ancien');

			$updatePoint($sale);

			$this->assertEquals([$ePointHome['id'], array_values($this->getAddressOther())], [$this->readSale($sale)['shopPoint'], $this->readAddress($sale)], $label.' : à domicile, elle prend l\'adresse du nouveau');

		}

	}

	/**
	 * Une commande au retrait porte encore l'adresse où l'ancien client se faisait livrer. Le client change, le mode est
	 * retiré, puis un domicile choisi : le formulaire et l'API, qui montrent l'adresse dès le mode retiré, n'ont plus celle de
	 * l'ancien, et la commande reçoit celle du nouveau.
	 */
	public function testAddressHiddenByAPlaceIsRemoved(): void {

		$ePointHome = $this->createPoint(\shop\Point::HOME);
		$eCustomer = $this->createCustomerOther($this->createUserOther());

		$gestures = [
			'API' => [
				fn(int $sale) => $this->updateCustomerByApi($sale, $eCustomer),
				fn(int $sale, \shop\Point $ePoint) => $this->assertEquals(200, $this->updateSale($sale, ['shopPoint' => $ePoint['id'] ?? NULL] + $this->readSale($sale))['status'], 'API : la commande renvoyée entière change de mode'),
			],
			'écran' => [
				fn(int $sale) => $this->replayCustomer($sale, $eCustomer),
				// Au retrait, le formulaire n'a pas d'adresse
				fn(int $sale, \shop\Point $ePoint) => $this->replayScreen($sale, $ePoint, $ePoint->empty() ? [] : array_combine(self::ADDRESS_PROPERTIES, $this->readAddress($sale))),
			],
		];

		foreach($gestures as $label => [$updateCustomer, $updatePoint]) {

			$sale = $this->createOrderMovedToPlace($ePointHome);

			$updateCustomer($sale);
			$updatePoint($sale, new \shop\Point());

			$this->assertEquals([$eCustomer['id'], NULL, self::ADDRESS_NONE], [$this->readSale($sale)['customer'], $this->readSale($sale)['shopPoint'], $this->readAddress($sale)], $label.' : la commande est au nouveau client, sans mode ni adresse');

			$updatePoint($sale, $ePointHome);

			$this->assertEquals([$ePointHome['id'], array_values($this->getAddressOther())], [$this->readSale($sale)['shopPoint'], $this->readAddress($sale)], $label.' : à domicile, elle prend l\'adresse du nouveau');

		}

	}

	/** Le même client renvoyé, à l'écran ou par l'API, ne change rien à l'adresse, que la commande soit sans mode ou au retrait. */
	public function testSameCustomerKeepsTheAddress(): void {

		$sales = [
			'sans mode' => $this->createOrderWithAddress(),
			'au retrait' => $this->createOrderMovedToPlace($this->createPoint(\shop\Point::HOME)),
		];

		foreach($sales as $label => $sale) {

			$address = $this->readAddress($sale);

			$this->updateCustomerByApi($sale, $this->getCustomer());
			$this->assertEquals($address, $this->readAddress($sale), $label.', API : l\'adresse reste');

			$this->replayCustomer($sale, $this->getCustomer());
			$this->assertEquals($address, $this->readAddress($sale), $label.', écran : l\'adresse reste');

		}

	}

	/** Deux fiches fusionnées sont la même personne : sa commande sans mode change de fiche et garde l'adresse saisie. */
	public function testMergeKeepsTheAddress(): void {

		$sale = $this->createOrderWithAddress();

		$eCustomerKept = $this->createCustomerOther(new \user\User());

		$getCustomer = fn(Customer $eCustomer) => Customer::model()
			->select(CustomerMergeLib::getSelection())
			->whereId($eCustomer)
			->get();

		$fw = new \FailWatch();

		CustomerMergeLib::merge($getCustomer($eCustomerKept), $getCustomer($this->getCustomer()));

		$this->assertTrue($fw->ok(), 'précondition : les deux fiches fusionnent');
		$this->assertEquals([$eCustomerKept['id'], array_values($this->getAddressSent())], [$this->readSale($sale)['customer'], $this->readAddress($sale)], 'la commande est à la fiche gardée, avec son adresse');

	}

	/** Une vente hors boutique et une commande livrée à domicile gardent leur adresse quand leur client change : rien n'en remettrait une. */
	public function testAddressOfTheOtherSalesStays(): void {

		$sales = [
			'livrée à domicile' => $this->createOrder($this->createPoint(\shop\Point::HOME)),
			'hors boutique' => $this->createSale(properties: [
				'preparationStatus' => Sale::CONFIRMED,
				'deliveryStreet1' => '1 rue de la vente',
				'deliveryPostcode' => '63000',
				'deliveryCity' => 'Clermont-Ferrand',
				'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			])['id'],
		];

		$eCustomer = $this->createCustomerOther($this->createUserOther());

		foreach($sales as $label => $sale) {

			$this->updateCustomerByApi($sale, $eCustomer);

			$this->assertEquals([$eCustomer['id'], '1 rue de la vente'], [$this->readSale($sale)['customer'], $this->readAddress($sale)[0]], $label.' : l\'adresse reste');

		}

	}

	/** Une commande qui n'a aucune adresse prend celle du compte. Un pays seul n'en est pas une. */
	public function testAccountGivesTheMissingAddress(): void {

		$address = $this->poseUserAddress();
		$ePointHome = $this->createPoint(\shop\Point::HOME);

		foreach(['adresse vide' => NULL, 'pays seul' => \user\CountryLib::getByCode('BE')['id']] as $label => $country) {

			$sale = $this->createOrder(new \shop\Point());
			$body = ['shopPoint' => $ePointHome['id'], 'deliveryCountry' => $country] + $this->readSale($sale);

			$this->assertEquals([NULL, NULL, NULL, NULL, $country], array_map(fn(string $property) => $body[$property], self::ADDRESS_PROPERTIES), 'précondition, '.$label);
			$this->assertEquals([200, $address], [$this->updateSale($sale, $body)['status'], $this->readAddress($sale)], $label.' : la commande prend l\'adresse du compte');

		}

	}

	/** Une adresse incomplète est refusée avant de remplacer quoi que ce soit : la ville suffit à dire si la commande en a une. */
	public function testAddressWithoutCityIsRefused(): void {

		$this->poseUserAddress();

		$sale = $this->createOrder(new \shop\Point());

		$response = $this->updateSale($sale, ['shopPoint' => $this->createPoint(\shop\Point::HOME)['id'], 'deliveryStreet1' => '9 rue envoyée', 'deliveryPostcode' => '35000'] + $this->readSale($sale));

		$this->assertEquals([400, ['Sale::deliveryCity.check', 'Sale::deliveryAddress.empty']], [$response['status'], array_column($response['body'], 'code')], 'l\'adresse sans ville est refusée');
		$this->assertEquals([NULL, self::ADDRESS_NONE], [$this->readSale($sale)['shopPoint'], $this->readAddress($sale)], 'et la commande n\'a pas changé');

	}

	/** D'un point de retrait au domicile, l'adresse est refusée avec le mode, et enregistrée par un second appel. */
	public function testAddressFromAPlaceNeedsASecondCall(): void {

		$address = $this->poseUserAddress();

		$ePointPlace = $this->createPoint(\shop\Point::PLACE);
		$ePointHome = $this->createPoint(\shop\Point::HOME);

		$sale = $this->createOrder($ePointPlace);
		$sent = $this->getAddressSent();

		$response = $this->updateSale($sale, ['shopPoint' => $ePointHome['id']] + $sent + $this->readSale($sale));

		$this->assertEquals([400, ['property_not_written']], [$response['status'], array_values(array_unique(array_column($response['body'], 'code')))], 'l\'adresse envoyée avec le mode est refusée');
		$this->assertEquals([$ePointPlace['id'], self::ADDRESS_NONE], [$this->readSale($sale)['shopPoint'], $this->readAddress($sale)], 'et la commande n\'a pas changé');

		$this->assertEquals([200, $address], [$this->updateSale($sale, ['shopPoint' => $ePointHome['id']] + $this->readSale($sale))['status'], $this->readAddress($sale)], 'premier appel : la commande prend l\'adresse du compte');
		$this->assertEquals([200, array_values($sent)], [$this->updateSale($sale, $sent + $this->readSale($sale))['status'], $this->readAddress($sale)], 'second appel : elle prend l\'adresse envoyée');

	}

	/**
	 * Le nom que l'écran donne au champ est refusé par `property_unknown`, comme tout nom que la ressource ne connait pas :
	 * à côté de `shopPoint` comme sans lui, en modification comme en création. Accepté, il ne changerait rien derrière un 2xx.
	 */
	public function testScreenNameIsRefused(): void {

		$ePoint = $this->createPoint(\shop\Point::PLACE);
		$other = $this->createPoint(\shop\Point::PLACE)['id'];

		$sale = $this->createOrder($ePoint);
		$read = $this->readSale($sale);

		foreach([
			'à côté de shopPoint' => ['shopPointPermissive' => $other] + $read,
			'sans shopPoint' => ['shopPointPermissive' => $other] + array_diff_key($read, ['shopPoint' => TRUE]),
			'nommé dans properties' => ['properties' => ['shopPointPermissive'], 'shopPointPermissive' => $other],
			'avec un autre champ nommé' => ['properties' => ['comment'], 'comment' => 'Modifié', 'shopPointPermissive' => $other],
		] as $label => $body) {

			$response = $this->updateSale($sale, $body);

			$this->assertEquals([400, ['property_unknown']], [$response['status'], array_column($response['body'], 'code')], $label.' : le nom est refusé');
			$this->assertEquals($read, $this->readSale($sale), $label.' : la commande ne bouge pas');

		}

		$body = [
			'customer' => $this->getCustomer()['id'],
			'deliveredAt' => \Clock::date(),
			'shipping' => NULL,
			'preparationStatus' => Sale::DRAFT,
			'productsList' => []
		];

		$response = $this->callApi('POST', 'sale', body: ['shopPointPermissive' => $other] + $body);

		$this->assertEquals([400, ['property_unknown']], [$response['status'], array_column($response['body'], 'code')], 'création : le nom est refusé');
		$this->assertEquals(201, $this->callApi('POST', 'sale', body: $body)['status'], 'témoin : sans lui, la vente est créée');

	}

	/** Une valeur qui ne désigne aucun mode reçoit la phrase d'un mode inexistant, pas celle du panier d'une boutique. */
	public function testPointOfAWrongTypeIsRefused(): void {

		$sale = $this->createOrder($this->createPoint(\shop\Point::PLACE));

		$response = $this->updateSale($sale, ['properties' => ['shopPoint'], 'shopPoint' => 'abc']);

		$this->assertEquals([400, ['Sale::shopPoint.check']], [$response['status'], array_column($response['body'], 'code')], 'un texte est refusé');
		$this->assertEquals(AlertUi::getError('Sale::shopPoint.unknown', []), $response['body'][0]['message'] ?? NULL, 'la phrase est celle d\'un mode inexistant');

	}

	/** Un mode étranger, supprimé ou inexistant est refusé par son nom, et la vente garde le sien. */
	public function testUnknownPointIsRefused(): void {

		$eStructureForeign = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		$ePoint = $this->createPoint(\shop\Point::PLACE);
		$ePointForeign = $this->createPoint(\shop\Point::PLACE, $eStructureForeign);
		$ePointDeleted = $this->createPoint(\shop\Point::PLACE);

		\shop\Point::model()->update($ePointDeleted, ['status' => \shop\Point::DELETED]);

		$sale = $this->createOrder($ePoint);

		foreach(['le point d\'une autre structure' => $ePointForeign['id'], 'un point supprimé' => $ePointDeleted['id'], 'un point inexistant' => 999999999] as $label => $point) {

			$response = $this->updateSale($sale, ['shopPoint' => $point] + $this->readSale($sale));

			$this->assertEquals([400, ['Sale::shopPoint.unknown']], [$response['status'], array_column($response['body'], 'code')], $label.' est refusé');
			$this->assertEquals($ePoint['id'], $this->readSale($sale)['shopPoint'], $label.' : la vente garde son point');

		}

	}

	/** Dans une boutique collective, les modes de livraison sont à la structure qui la tient, pas au producteur qui vend. */
	public function testSharedShopTakesThePointsOfItsStructure(): void {

		$eStructureShop = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		$ePoint = $this->createPoint(\shop\Point::PLACE, $eStructureShop);
		$ePointOther = $this->createPoint(\shop\Point::PLACE, $eStructureShop);
		$ePointProducer = $this->createPoint(\shop\Point::PLACE);

		$sale = $this->createOrder($ePoint, $this->createShopSharedOther($eStructureShop));

		$this->assertEquals(200, $this->updateSale($sale, $this->readSale($sale))['status'], 'la commande se renvoie telle quelle');
		$this->assertEquals([200, $ePointOther['id']], [$this->updateSale($sale, ['properties' => ['shopPoint'], 'shopPoint' => $ePointOther['id']])['status'], $this->readSale($sale)['shopPoint']], 'un autre point de la boutique est accepté');

		$response = $this->updateSale($sale, ['properties' => ['shopPoint'], 'shopPoint' => $ePointProducer['id']]);

		$this->assertEquals([400, ['Sale::shopPoint.unknown']], [$response['status'], array_column($response['body'], 'code')], 'le point du producteur est refusé');

	}

	/** L'écran de la vente garde son geste : le mode change, l'adresse suit, et un mode étranger n'est pas enregistré. */
	public function testScreenStillMovesTheAddress(): void {

		$address = $this->poseUserAddress();

		$ePointHome = $this->createPoint(\shop\Point::HOME);
		$ePointForeign = $this->createPoint(\shop\Point::PLACE, \structure\StructureLib::getById(\structure\FixtureLib::F2));

		$sale = $this->createOrder($this->createPoint(\shop\Point::PLACE));

		\user\ConnectionLib::setOnline($this->getAdmin());

		$post = ['id' => $sale, 'comment' => '', 'deliveredAt' => \Clock::date(), 'discountPercent' => '0', 'discountValue' => '0', 'shipping' => '', 'shippingVatRate' => ''];

		$this->assertEquals(\ReloadAction::class, get_class($this->replayPost('selling/sale:doUpdate', ['shopPointPermissive' => (string)$ePointHome['id']] + $post)), 'l\'écran enregistre le mode de livraison');
		$this->assertEquals([$ePointHome['id'], $address], [$this->readSale($sale)['shopPoint'], $this->readAddress($sale)], 'et la vente prend l\'adresse du client');

		\user\ConnectionLib::setOnline($this->getAdmin());

		$this->assertTrue($this->replayPost('selling/sale:doUpdate', ['shopPointPermissive' => (string)$ePointForeign['id']] + $post) instanceof \ReloadAction === FALSE, 'un mode étranger est refusé');
		$this->assertEquals($ePointHome['id'], $this->readSale($sale)['shopPoint'], 'et la vente garde le sien');

	}

	/** Le formulaire d'une commande sans mode poste le mode et l'adresse ensemble : l'adresse saisie reste, le compte remplace une adresse vide. */
	public function testScreenKeepsTheAddressTyped(): void {

		$address = $this->poseUserAddress();

		$ePointHome = $this->createPoint(\shop\Point::HOME);
		$sent = $this->getAddressSent();

		foreach([
			'adresse saisie' => [$sent, array_values($sent)],
			'adresse laissée vide' => [['deliveryCountry' => $sent['deliveryCountry']], $address],
		] as $label => [$typed, $expected]) {

			$sale = $this->createOrder(new \shop\Point());

			$this->replayScreen($sale, $ePointHome, $typed + array_fill_keys(self::ADDRESS_PROPERTIES, NULL));

			$this->assertEquals([$ePointHome['id'], $expected], [$this->readSale($sale)['shopPoint'], $this->readAddress($sale)], $label.' : l\'adresse de la commande');

		}

	}

}
?>
