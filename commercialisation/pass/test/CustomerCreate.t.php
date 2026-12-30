<?php
namespace pass;

/**
 * Un client se crée depuis la recherche de « Ajouter un abonné » et de « Ajouter des abonnés » : le rang « Ajouter un
 * nouveau client » de cette recherche ouvre le panneau du client de la caisse (`origin=field`), qui crée un particulier et
 * le rend au champ qui l'a ouvert au lieu de mener à sa fiche. La caisse partage la même origine
 * (`selling/test/MarketDeviceCustomer.t.php`).
 *
 * Lancement : dev/test package=pass file=CustomerCreate
 */
class CustomerCreateTest extends PassFixtureTest {

	public function testSingleFieldOffersTheCreation(): void {

		$body = $this->getBody(new \util\FormUi()->dynamicGroup(new Pass(['structure' => $this->eStructure, 'offer' => $this->createOffer()]), 'customer*'));

		$this->assertCreationOffered($body, '« Ajouter un abonné »');

	}

	public function testMultipleFieldOffersTheCreation(): void {

		$html = new \util\FormUi()->dynamicGroup(new Pass(['structure' => $this->eStructure, 'offer' => $this->createOffer(), 'cCustomer' => new \Collection()]), 'customers');

		$this->assertEquals(1, preg_match('/data-autocomplete-field="customers\[\]"/', $html), 'témoin : le champ multiple de « Ajouter des abonnés »');

		$this->assertCreationOffered($this->getBody($html), '« Ajouter des abonnés »');

	}

	// Les deux recherches écartent les points de vente (`PassUi::getCustomerQuery()`), quel que soit le règlement de l'offre
	public function testFieldsQueryIndividuals(): void {

		$fields = [
			'customer*' => fn(Offer $eOffer) => new Pass(['structure' => $this->eStructure, 'offer' => $eOffer]),
			'customers' => fn(Offer $eOffer) => new Pass(['structure' => $this->eStructure, 'offer' => $eOffer, 'cCustomer' => new \Collection()]),
		];

		$offers = [
			'réglée par la cagnotte' => $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6, 'paymentMode' => Offer::WALLET]),
			'réglée à la souscription' => $this->createOffer(),
		];

		foreach($fields as $field => $build) {
			foreach($offers as $name => $eOffer) {
				$this->assertEquals(\selling\Customer::INDIVIDUAL, $this->getBody(new \util\FormUi()->dynamicGroup($build($eOffer), $field))['destination'] ?? NULL, $field.' : une offre '.$name.' ne cherche que les clients individuels');
			}
		}

	}

	/**
	 * « Ajouter les clients d'un groupe » tel que sa page et sa vue le construisent : les cas ci-dessus posent eux-mêmes
	 * l'abonnement du champ, et ne disent rien de celui que le panneau lui donne.
	 */
	public function testGroupPanelQueriesForItsOffer(): void {

		$this->setAdminOnline();

		$eCustomerGroup = $this->getCustomerGroup();

		$eCustomer = $this->getCustomer();
		$eCustomer['groups'] = [$eCustomerGroup['id']];
		\selling\CustomerLib::update($eCustomer, ['groups']);

		$this->setContracts();

		$body = [
			'structure' => $this->eStructure['id'],
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'new' => 1,
			'origin' => 'field',
		];

		$offers = [
			'réglée à la souscription' => $this->createOffer(),
			'réglée par la cagnotte' => $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6, 'paymentMode' => Offer::WALLET]),
		];

		foreach($offers as $name => $eOffer) {

			$get = ['offer' => (string)$eOffer['id'], 'group' => (string)$eCustomerGroup['id']];

			$data = $this->getViewData($this->runPageAs('ajax', 'pass/pass', 'createCollection', 'GET', $get));

			$this->assertEquals([$eCustomer['id']], $data->cCustomer->getIds(), 'témoin : le client du groupe, offre '.$name);
			$this->assertEquals($body, $this->getBody($this->renderPanel('pass/pass', 'createCollection', $get)), 'la recherche du panneau, offre '.$name);

		}

	}

	/**
	 * Le panneau ouvert par le rang reposte l'origine et ne fait pas choisir la catégorie ; une catégorie postée ne
	 * change rien, le client est un particulier rendu au champ.
	 */
	public function testCreatedForTheField(): void {

		$this->setAdminOnline();

		$data = $this->getViewData($this->runPage('selling/customer', 'create', 'GET', [
			'structure' => $this->eStructure['id'],
			'origin' => 'field',
		]));

		$this->assertEquals('field', $data->origin);

		$panel = new \selling\CustomerUi()->create($data->e, $data->eDocument, $data->origin);

		$this->assertEquals(1, preg_match('/<input[^>]*name="origin"[^>]*value="field"/', $panel->body), 'le formulaire reposte l\'origine');
		$this->assertEquals(0, preg_match('/name="category"/', $panel->body), 'la catégorie ne se choisit pas');

		$country = (string)$this->eStructure['legalCountry']['id'];

		$data = $this->getViewData($this->runPage('selling/customer', 'doCreate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'origin' => 'field',
			'category' => \selling\Customer::PRO,
			'firstName' => 'Zoé',
			'lastName' => 'Marchand',
			'commercialName' => 'Marchand SARL',
			'invoiceCountry' => $country,
			'deliveryCountry' => $country,
			'vatApplication' => \selling\Customer::NORMAL,
		]));

		$eCustomer = \selling\Customer::model()
			->select(['type', 'destination', 'name', 'structure'])
			->whereId($data->e['id'])
			->get();

		$this->assertEquals(\selling\Customer::PRIVATE, $eCustomer['type'], 'une catégorie postée ne change rien');
		$this->assertEquals(\selling\Customer::INDIVIDUAL, $eCustomer['destination']);
		$this->assertTrue($eCustomer['structure']->is($this->eStructure));
		$this->assertEquals('Zoé MARCHAND', $eCustomer['name']);

		$autocomplete = \selling\CustomerUi::getAutocomplete($data->e);

		$this->assertEquals($data->e['id'], $autocomplete['value'], 'le client rendu au champ');

	}

	private function getBody(string $html): array {

		if($this->assertDecorPresent(preg_match('/data-autocomplete-body="([^"]*)"/', $html, $match) === 1, 'le corps de la recherche du client') === FALSE) {
			return [];
		}

		return json_decode(html_entity_decode($match[1], ENT_QUOTES), TRUE);

	}

	private function assertCreationOffered(array $body, string $form): void {

		// getBody() rend un corps vide quand le champ ne porte pas de recherche : le cas échoue alors sur ces deux lignes
		$this->assertEquals(\selling\Customer::PRIVATE, $body['type'] ?? NULL, $form.' ne cherche que les particuliers');
		$this->assertEquals('field', $body['origin'] ?? NULL, $form.' : le client créé revient au champ');

		$data = $this->getViewData($this->runPage('selling/customer', 'query', 'POST', $body + ['query' => 'zzz-aucun-client']));

		$this->assertTrue($data->hasNew, $form.' propose d\'ajouter un client');

		$create = \selling\CustomerUi::getAutocompleteCreate($this->eStructure, $data->origin);

		$this->assertEquals('/selling/customer:create?structure='.$this->eStructure['id'].'&origin=field', $create['link'], $form.' : le rang ouvre le panneau pour le champ');

	}

}
?>
