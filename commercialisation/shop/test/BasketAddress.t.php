<?php
namespace shop;

/**
 * L'adresse de livraison qu'un client connecté saisit au panier s'enregistre comme il l'a saisie, pays compris.
 *
 * Le formulaire montrait le pays et la route l'écartait : une adresse en Belgique restait en France sur le compte, sur
 * la fiche client et sur la commande.
 *
 * Le résumé que le panier rend ensuite nomme le pays quand il n'est pas français.
 *
 * L'envoi porte les champs du formulaire que la page rend : un champ ajouté à l'écran et oublié par la route rougit ici.
 *
 * Lancement : dev/test package=shop file=BasketAddress
 */
class BasketAddressTest extends ShopPageFixtureTest {

	private const array ADDRESS = [
		'deliveryStreet1' => '1 rue du Décor',
		'deliveryStreet2' => 'Bâtiment B',
		'deliveryPostcode' => '1000',
		'deliveryCity' => 'Bruxelles',
	];

	public function testAddressIsSavedAsTyped(): void {

		$eUser = $this->createUser();
		$eCustomer = $this->createCustomer($eUser);

		$address = $this->getAddressBelgium();

		$this->assertEquals(array_keys($address), $this->getFormFields($eUser), 'l\'envoi porte chaque champ du formulaire, et lui seul');

		$action = $this->postAddress($eUser, $address);

		$this->assertTrue($action instanceof \ViewAction, 'l\'adresse est acceptée, reçu '.$this->describe($action));

		$eUserRead = \user\UserLib::getById($eUser['id']);

		$this->assertEquals($address, $this->getAddress($eUserRead), 'le compte porte l\'adresse saisie, pays compris');
		$this->assertEquals($address['deliveryCountry'], $eUserRead['invoiceCountry']['id'], 'sans adresse de facturation, son pays suit celui de la livraison');

		$this->assertEquals($address, $this->getAddress(\selling\CustomerLib::getById($eCustomer['id'])), 'la fiche client porte la même adresse');

	}

	public function testInvoiceCountryStays(): void {

		$eUser = $this->createUser([
			'invoiceStreet1' => '2 rue du Décor',
			'invoicePostcode' => '63000',
			'invoiceCity' => 'Clermont-Ferrand'
		]);

		$address = $this->getAddressBelgium();

		$this->postAddress($eUser, $address);

		$eUserRead = \user\UserLib::getById($eUser['id']);

		$this->assertEquals($address['deliveryCountry'], $eUserRead['deliveryCountry']['id'], 'contrôle : le pays de livraison change');
		$this->assertEquals($this->getCountry('FR'), $eUserRead['invoiceCountry']['id'], 'le pays d\'une adresse de facturation déjà saisie ne suit pas');

	}

	public function testMissingCountryIsRefused(): void {

		$eUser = $this->createUser();

		$action = $this->postAddress($eUser, ['deliveryCountry' => ''] + $this->getAddressBelgium());

		$this->assertTrue($action instanceof \FailAction, 'une adresse sans pays est refusée, reçu '.$this->describe($action));
		$this->assertEquals("User::deliveryCountry.check: Choisissez le pays de livraison dans la liste.\n", $this->describe($action), 'le refus nomme le pays, avec son message');

		$eUserRead = \user\UserLib::getById($eUser['id']);

		$this->assertEquals([NULL, $this->getCountry('FR')], [$eUserRead['deliveryCity'], $eUserRead['deliveryCountry']['id']], 'rien ne s\'écrit');

	}

	/** Le panier résume l'adresse enregistrée, et n'y nomme le pays que lorsqu'il n'est pas français. */
	public function testSummaryNamesForeignCountry(): void {

		$eUser = $this->createUser();

		$this->assertEquals(NULL, $this->getSummary($eUser), 'contrôle : sans adresse, aucun résumé');

		$this->postAddress($eUser, $this->getAddressBelgium());

		$this->assertEquals(
			['1 rue du Décor', 'Bâtiment B', '1000 Bruxelles', 'Belgique'],
			$this->getSummary(\user\UserLib::getById($eUser['id'])),
			'une adresse en Belgique nomme son pays'
		);

		$france = [
			'deliveryStreet2' => '',
			'deliveryPostcode' => '63000',
			'deliveryCity' => 'Clermont-Ferrand',
			'deliveryCountry' => $this->getCountry('FR')
		] + $this->getAddressBelgium();

		$this->postAddress($eUser, $france);

		$this->assertEquals(
			['1 rue du Décor', '63000 Clermont-Ferrand'],
			$this->getSummary(\user\UserLib::getById($eUser['id'])),
			'une adresse en France ne nomme pas son pays'
		);

		$this->postAddress($eUser, [
			'deliveryPostcode' => '97400',
			'deliveryCity' => 'Saint-Denis',
			'deliveryCountry' => $this->getCountry('RE')
		] + $france);

		$this->assertEquals(
			['1 rue du Décor', '97400 Saint-Denis'],
			$this->getSummary(\user\UserLib::getById($eUser['id'])),
			'une adresse à La Réunion, département français, ne nomme pas son pays'
		);

	}

	private function getAddressBelgium(): array {
		return self::ADDRESS + ['deliveryCountry' => $this->getCountry('BE')];
	}

	private function getAddress(\Element $e): array {
		return $e->extracts(array_keys(self::ADDRESS)) + ['deliveryCountry' => $e['deliveryCountry']['id']];
	}

	private function getCountry(string $code): int {

		$eCountry = \user\Country::model()
			->select('id')
			->whereCode($code)
			->get();

		$this->assertTrue($eCountry->notEmpty(), 'décor : le pays '.$code.' existe');

		return $eCountry['id'];

	}

	/** Un compte client en France, sans adresse de livraison. */
	private function createUser(array $values = []): \user\User {

		$eUser = new \user\User($values + [
			'firstName' => 'Client',
			'lastName' => 'Panier '.uniqid(),
			'email' => 'zztest-panier-'.uniqid().'@example.org',
			'visibility' => \user\User::PRIVATE,
			'type' => \user\User::PRIVATE,
			'deliveryCountry' => new \user\Country(['id' => $this->getCountry('FR')]),
			'invoiceCountry' => new \user\Country(['id' => $this->getCountry('FR')]),
			'roleCustomer' => TRUE,
			'roleProducer' => FALSE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Sans build() : il jugerait la saisie d'une inscription, et le test veut un compte déjà ouvert
		\user\UserLib::create($eUser);

		return \user\UserLib::getById($eUser['id']);

	}

	private function createCustomer(\user\User $eUser): \selling\Customer {

		// Sans build() : il jugerait la saisie d'une fiche, et le test veut celle qu'une première commande a rattachée au compte
		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'user' => $eUser,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => $eUser['firstName'],
			'lastName' => $eUser['lastName'],
			'invoiceCountry' => $eUser['invoiceCountry'],
			'deliveryCountry' => $eUser['deliveryCountry']
		]);

		\selling\CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	/** Les champs de l'adresse, dans l'ordre où le panier les montre. */
	private function getFormFields(\user\User $eUser): array {

		$h = new BasketUi()->getAddressForm(new Shop(['fqn' => 'zztest']), new Date(['id' => 1]), $eUser, withForm: TRUE);

		preg_match_all('/ name="(delivery[^"]+)"/', $h, $matches);

		return $matches[1];

	}

	/** Les lignes de l'adresse telles que le panier les résume, NULL quand il n'en résume aucune. */
	private function getSummary(\user\User $eUser): ?array {

		$h = new BasketUi()->getAddress($eUser);

		if(preg_match('/<dd class="shop-basket-address-lines"[^>]*>(.*?)<\/dd>/s', $h, $matches) === 0) {
			return NULL;
		}

		return array_map(
			fn($line) => trim(html_entity_decode($line, ENT_QUOTES)),
			preg_split('/<br ?\/?>/', $matches[1])
		);

	}

	private function postAddress(\user\User $eUser, array $address): ?\Action {

		$eShop = $this->createShop();
		$eDate = $this->createDate($eShop, 5);

		[, $action] = $this->executePage('shop/public/'.$eShop['fqn'].'/'.$eDate['id'].'/:doUpdateAddress', [], $eUser, $address);

		return $action;

	}

	private function describe(?\Action $action): string {
		return ($action instanceof \FailAction) ? (string)$action->getFailWatch() : (($action === NULL) ? 'aucune action' : get_class($action));
	}

}
?>
