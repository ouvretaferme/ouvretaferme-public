<?php
namespace mail;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La liste des contacts (`/ferme/{id}/contacts`) et la barre que l'écran d'une structure pose sous ses onglets : chaque
 * critère de l'adresse, y compris ceux qu'aucun écran ne propose, rend les mêmes contacts, a son jeton, et la
 * récupération des adresses le suit. Puis ce que porte la barre selon l'état de la liste, celle des campagnes et
 * l'affiche d'une structure qui n'en a aucune, et le formulaire qu'une AMAP garde.
 *
 * Les adresses attendues sont écrites en clair, sur un décor où chaque critère sépare un contact des autres. La liste
 * ouverte, sa largeur et le glissement d'un écran à l'autre se jugent dans Chrome.
 *
 * Isolation : une transaction par méthode, annulée en tearDown(). Aucun e-mail ne part.
 *
 * Lancement : dev/test package=mail file=ContactOmnibox
 */
class ContactOmniboxTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return Contact::model();
	}

	public function testEachCriterionKeepsItsContactsItsTokenAndItsExport(): void {

		[$eShop, $eCustomerGroup] = $this->createContacts();

		foreach([
			'une adresse' => [['email' => 'zztest-in'], ['inscrit'], ['inscrit'], []],
			'les inscrits' => [['newsletter' => 'yes'], ['inscrit'], ['inscrit'], ['Inscrits à la newsletter']],
			'les non inscrits' => [['newsletter' => 'no'], ['boutique', 'groupe', 'pro', 'refus', 'simple'], ['boutique', 'groupe', 'pro', 'simple'], ['Non inscrits à la newsletter']],
			'une boutique' => [['shop' => (string)$eShop['id']], ['boutique'], ['boutique'], ['Clients de Boutique du décor']],
			'les refus' => [['optIn' => 'no'], ['refus'], [], ['Consentement refusé']],
			'les particuliers' => [['category' => \selling\Customer::PRIVATE], ['boutique', 'groupe'], ['boutique', 'groupe'], ['Clients particuliers']],
			'les professionnels' => [['category' => \selling\Customer::PRO], ['pro'], ['pro'], ['Clients professionnels']],
			'un groupe' => [['group' => (string)$eCustomerGroup['id']], ['groupe'], ['groupe'], ['Groupe de clients '.$eCustomerGroup['id']]],
			'une boutique et les particuliers' => [['shop' => (string)$eShop['id'], 'category' => \selling\Customer::PRIVATE], ['boutique'], ['boutique'], ['Clients de Boutique du décor', 'Clients particuliers']],
			'une boutique et les professionnels' => [['shop' => (string)$eShop['id'], 'category' => \selling\Customer::PRO], [], NULL, ['Clients de Boutique du décor', 'Clients professionnels']],
			'une boutique, qui prime sur un groupe' => [['shop' => (string)$eShop['id'], 'group' => (string)$eCustomerGroup['id']], ['boutique'], ['boutique'], ['Clients de Boutique du décor']],
			'des valeurs inconnues' => [['optIn' => 'yes', 'newsletter' => 'zztest'], ['boutique', 'groupe', 'inscrit', 'pro', 'refus', 'simple'], ['boutique', 'groupe', 'inscrit', 'pro', 'simple'], []],
			'deux critères' => [['newsletter' => 'no', 'category' => \selling\Customer::PRO], ['pro'], ['pro'], ['Non inscrits à la newsletter', 'Clients professionnels']],
		] as $case => [$query, $listed, $exported, $tokens]) {

			$query += ['email' => 'zztest-', 'sort' => 'email'];
			$document = $this->renderContacts($query);

			$this->assertEquals($listed, $this->getListed($document), 'la liste filtrée par '.$case);
			$this->assertEquals(['Adresses contenant '.$query['email'], ...$tokens], array_keys($this->getTokens($document)), 'les jetons de la recherche par '.$case);

			// Une liste vide n'a rien à récupérer (testTheBarFollowsTheList())
			if($exported !== NULL) {
				$this->assertEquals($exported, $this->getExported($document), 'les adresses récupérées par '.$case);
			}

		}

	}

	/** « 0 » ne filtre pas la liste : un jeton annoncerait une recherche qui n'a pas lieu. */
	public function testAZeroHasNoToken(): void {

		$this->createContacts();

		$document = $this->renderContacts(['email' => '0', 'sort' => 'email']);

		$this->assertEquals(['boutique', 'groupe', 'inscrit', 'pro', 'refus', 'simple'], $this->getListed($document));
		$this->assertEquals([], $this->getTokens($document));

	}

	/** La croix d'un jeton ne retire que lui, y compris à côté d'un critère qu'aucun écran ne propose. */
	public function testATokenRemovesOnlyItself(): void {

		[$eShop] = $this->createContacts();

		$tokens = $this->getTokens($this->renderContacts(['email' => 'zztest-', 'shop' => (string)$eShop['id'], 'optIn' => 'no']));

		$this->assertEquals([
			'Adresses contenant zztest-' => ['shop' => (string)$eShop['id'], 'optIn' => 'no'],
			'Clients de Boutique du décor' => ['email' => 'zztest-', 'optIn' => 'no'],
			'Consentement refusé' => ['email' => 'zztest-', 'shop' => (string)$eShop['id']],
		], $tokens);

	}

	/**
	 * La recherche propose l'adresse tapée, les inscrits et chaque boutique de la structure, et rien de ce que seule
	 * l'adresse porte. Un choix garde les critères posés.
	 */
	public function testTheListOffersWhatTheFormOffered(): void {

		[$eShop] = $this->createContacts();

		$suggestions = [];

		$omnibox = $this->renderContacts(['email' => 'zztest-', 'group' => '12'])->querySelector('.util-page-gestures .util-omnibox');

		foreach(json_decode($omnibox->getAttribute('data-suggestions'), TRUE) as $suggestion) {
			$suggestions[$suggestion['group']][$suggestion['label']] = $this->getQuery($suggestion['url']);
		}

		$this->assertEquals(['Adresse e-mail', 'Newsletter', 'Clients d\'une boutique'], array_keys($suggestions));
		$this->assertEquals(['Adresses contenant {value}' => ['group' => '12', 'email' => '{value}']], $suggestions['Adresse e-mail']);
		$this->assertEquals(['newsletter' => 'yes', 'email' => 'zztest-', 'group' => '12'], $suggestions['Newsletter']['Inscrits'] ?? NULL);
		$this->assertEquals(['shop' => (string)$eShop['id'], 'email' => 'zztest-', 'group' => '12'], $suggestions['Clients d\'une boutique']['Boutique du décor'] ?? NULL);

	}

	/** Une boutique ouvre la liste avec ses adresses. Ce détour n'est pas un jeton, et retirer la boutique le quitte. */
	public function testAShopOpensTheListWithItsAddresses(): void {

		[$eShop] = $this->createContacts();

		$document = $this->renderContacts(['shop' => (string)$eShop['id'], 'source' => 'shop']);

		$this->assertEquals(['boutique'], $this->getListed($document));
		$this->assertEquals('Contact.loadExport()', $document->querySelector('#contact-export')->getAttribute('onrender'), 'les adresses ne se récupèrent plus d\'elles-mêmes');
		$this->assertEquals(['boutique'], $this->getExported($document));
		$this->assertEquals(['Clients de Boutique du décor' => []], $this->getTokens($document));

		$this->assertEquals(NULL, $this->renderContacts(['shop' => (string)$eShop['id']])->querySelector('#contact-export')->getAttribute('onrender'), 'une recherche de l\'écran récupère les adresses sans qu\'on le demande');

	}

	/**
	 * Le bouton de la barre garde les mêmes mots avec ou sans critère, plus courts au téléphone : c'est le bloc des adresses qui dit qu'il suit la
	 * recherche. Une AMAP garde son titre, son bouton le dit déjà.
	 */
	public function testTheExportSaysItFollowsTheSearch(): void {

		$this->createContacts();

		$labels = [];

		foreach([
			'sans critère' => [[], 'Liste des e-mails'],
			'un tri' => [['sort' => 'email'], 'Liste des e-mails'],
			'une valeur qui ne filtre rien' => [['optIn' => 'yes'], 'Liste des e-mails'],
			'une adresse' => [['email' => 'zztest-'], 'Adresses e-mail de cette recherche'],
			'un critère de l\'adresse seule' => [['category' => \selling\Customer::PRO], 'Adresses e-mail de cette recherche'],
		] as $case => [$query, $title]) {

			$link = $this->renderContacts($query)->querySelector('.util-page-gestures #contact-export-link');
			$labels[] = array_map(fn(\Dom\Element $node) => $node->className.' '.$node->textContent, iterator_to_array($link->querySelectorAll('span'), FALSE));

			$this->assertEquals($title, $this->getExportTitle($this->getQuery($link->getAttribute('data-ajax'))), 'le titre des adresses récupérées avec '.$case);

		}

		$this->assertEquals(array_fill(0, count($labels), ['hide-xs-down Récupérer les adresses e-mail', 'hide-sm-up Récupérer les e-mails']), $labels, 'le bouton de la barre change de mots avec la recherche, ou ne dit pas ce qu\'il récupère');

		$this->assertEquals('Liste des e-mails', $this->getExportTitle(
			['id' => (string)$this->eStructure['id'], 'email' => 'zztest-'],
			function(\stdClass $data) {
				$data->eStructure = clone $data->eStructure;
				$data->eStructure['type'] = \structure\Structure::AMAP;
			}
		), 'une AMAP perd son titre');

	}

	/** La boutique d'une autre structure ne filtre rien : elle n'a ni jeton, ni nom dans la page. */
	public function testAShopOfAnotherStructureIsNotNamed(): void {

		$this->createContacts();

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$eShopOther = $this->inStructure($eStructureOther, fn() => $this->createShop('Boutique voisine', ['structure' => $eStructureOther]));

		$document = $this->renderContacts(['email' => 'zztest-', 'shop' => (string)$eShopOther['id']]);

		$this->assertEquals(6, count($this->getListed($document)));
		$this->assertEquals(['Adresses contenant zztest-'], array_keys($this->getTokens($document)));
		$this->assertFalse(str_contains($document->saveHtml(), 'Boutique voisine'));

	}

	/**
	 * Ce que porte la barre selon la liste : la création, la récupération et la recherche ; sans résultat, la recherche
	 * reste pour se corriger et il n'y a rien à récupérer ; sans contact, l'écran invite à en créer et n'a pas de barre.
	 */
	public function testTheBarFollowsTheList(): void {

		$create = '/mail/contact:createCollection?structure='.$this->eStructure['id'];

		$this->createContacts();

		foreach([
			'une liste' => [['email' => 'zztest-'], 1],
			'une recherche sans résultat' => [['email' => 'zztest-introuvable'], 0],
		] as $case => [$query, $export]) {

			$document = $this->renderContacts($query, $header);

			$this->assertEquals(1, $document->querySelectorAll('.tabs-page > .tabs-page-head + .util-page-gestures')->length, $case.' pose sa barre sous les onglets');
			$this->assertEquals(1, $document->querySelectorAll('.util-page-gestures .util-gestures-bar-start > a[href="'.$create.'"]')->length, $case.' garde la création');
			$this->assertEquals($export, $document->querySelectorAll('.util-page-gestures #contact-export-link')->length, $case.' et sa récupération');
			$this->assertEquals($export, $document->querySelectorAll('#contact-export-link')->length, $case.' ne la pose qu\'une fois');
			$this->assertEquals(1, $document->querySelectorAll('.util-page-gestures .util-omnibox')->length, $case.' garde la recherche');
			$this->assertEquals(0, $document->querySelectorAll('#contact-search')->length, $case.' n\'a plus le formulaire');
			$this->assertFalse(str_contains($header, 'createCollection'), 'la tête de '.$case.' garde la création');

		}

		// La structure du décor a ses propres contacts : la page se rend sur la donnée qu'aurait une structure sans contact
		$document = $this->renderContacts([], $header, fn(\stdClass $data) => [$data->nContact, $data->cContact] = [0, new \Collection()]);

		$this->assertEquals(0, $document->querySelectorAll('.util-page-gestures, .util-omnibox, #contact-search')->length, 'une structure sans contact a une recherche');
		$this->assertEquals(1, $document->querySelectorAll('a[href="'.$create.'"]')->length, 'une structure sans contact n\'est invitée qu\'une fois à en créer');

	}

	/** Le texte d'une adresse et le nom d'une boutique se lisent comme du texte, dans les jetons et dans la liste des choix. */
	public function testSearchedTextIsText(): void {

		$tag = '<img src="zztest">';

		$this->createShop($tag);
		$document = $this->renderContacts(['email' => $tag]);

		$this->assertEquals(['Adresses contenant '.$tag], array_keys($this->getTokens($document)));
		$this->assertEquals(0, $document->querySelectorAll('img[src="zztest"]')->length);

		$suggestions = json_decode($document->querySelector('.util-page-gestures .util-omnibox')->getAttribute('data-suggestions'), TRUE);
		$this->assertTrue(in_array($tag, array_column($suggestions, 'label')), 'la boutique n\'est pas dans la liste des choix, le cas n\'éprouve plus son nom');

	}

	/** Une AMAP garde la loupe et la récupération de sa tête et de sa liste, son formulaire replié et aucune barre. */
	public function testAnAmapKeepsItsForm(): void {

		$this->createContact('simple');

		$document = $this->renderContacts(['email' => 'zztest-'], $header, template: new \AmapTemplate());

		$this->assertEquals(0, $document->querySelectorAll('.util-page-gestures, .util-omnibox')->length);
		$this->assertEquals(1, $document->querySelectorAll('#contact-search input[name="email"]')->length);
		$this->assertEquals(1, $document->querySelectorAll('.mb-1 > #contact-export-link')->length);
		$this->assertTrue(str_contains($header, encode('Lime.Search.toggle("#contact-search")')), 'la loupe ne déplie plus le formulaire');
		$this->assertTrue(str_contains($header, 'createCollection'), 'la tête d\'une AMAP perd la création');

	}

	/**
	 * Dès une campagne, la création est dans la barre sous les onglets, une fois, et l'affiche a disparu. Une page au-delà de
	 * la dernière n'a aucune campagne à montrer et la structure en a une : elle n'est pas invitée à créer la première.
	 */
	public function testCampaignsKeepTheirCreationUnderTheTabs(): void {

		$this->setCampaigns(1);

		foreach([
			'la liste' => [[], 1],
			'une page trop loin' => [['page' => '7'], 0],
		] as $case => [$query, $rows]) {

			$document = $this->renderCampaigns($query, $header);

			$this->assertEquals(1, $document->querySelectorAll('.tabs-page > .tabs-page-head + .util-page-gestures .util-gestures-bar-start > '.$this->getCampaignCreate())->length, $case.' pose la création sous les onglets');
			$this->assertEquals(1, $document->querySelectorAll($this->getCampaignCreate())->length, $case.' ne la pose qu\'une fois');
			$this->assertEquals(0, $document->querySelectorAll('.util-start-poster')->length, $case.' garde l\'affiche');
			$this->assertEquals($rows, $document->querySelectorAll('.campaign-table > .util-table-row')->length, 'les campagnes de '.$case);
			$this->assertFalse(str_contains($header, 'createSelect'), 'la tête de '.$case.' garde la création');

		}

	}

	/** Sans campagne, l'affiche est seule sous les onglets : elle porte la création et ne se masque pas. */
	public function testAStructureWithoutCampaignIsInvitedToCreateOne(): void {

		$this->setCampaigns(0);

		$document = $this->renderCampaigns([], $header);

		$this->assertEquals(['tabs-page', 'util-start-stage'], array_map(fn(\Dom\Element $node) => $node->classList->item($node->classList->length - 1), iterator_to_array($document->body->children, FALSE)), 'autre chose que l\'affiche suit les onglets');
		$this->assertEquals('Les campagnes d\'e-mailing', $document->querySelector('.util-start-poster h2')->textContent);
		$this->assertTrue(str_contains($document->querySelector('.util-start-poster')->textContent, 'aux clients d\'une boutique'), 'l\'affiche d\'une ferme ne parle pas de ses clients');
		$this->assertEquals(1, $document->querySelectorAll('.util-start-poster '.$this->getCampaignCreate())->length, 'l\'affiche ne porte pas la création');
		$this->assertEquals(1, $document->querySelectorAll('.util-start-poster .btn')->length, 'l\'affiche porte un autre bouton que la création');
		$this->assertEquals(0, $document->querySelectorAll('.util-page-gestures')->length, 'une structure sans campagne a une barre');
		$this->assertFalse(str_contains($header, 'createSelect'), 'la tête garde la création');

	}

	/** Qui ne peut pas créer une campagne lit l'affiche sans son bouton. */
	public function testTheInvitationHasNoButtonWithoutTheRight(): void {

		$this->setCampaigns(0);

		$eUserBefore = \user\ConnectionLib::getOnline();
		$document = $this->renderCampaigns([], $header, fn() => \user\ConnectionLib::setOnline(\user\UserLib::getByEmail('decor.f1.observateur@example.org')));

		try {
			$this->assertFalse(new \selling\Campaign(['structure' => $this->eStructure])->canCreate(), 'l\'observateur du décor crée une campagne, le cas n\'est plus éprouvé');
		} finally {
			\user\ConnectionLib::setOnline($eUserBefore);
		}

		$this->assertEquals(1, $document->querySelectorAll('.util-start-poster')->length, 'l\'écran n\'a plus rien à lire');
		$this->assertEquals(0, $document->querySelectorAll('.util-start-poster .btn')->length, 'l\'affiche propose de créer une campagne à qui ne le peut pas');

	}

	/** Une AMAP suit la même règle, avec son texte à elle et sa création dans sa tête, où sa barre la range. */
	public function testAnAmapIsInvitedOnceToo(): void {

		$asAmap = function(\stdClass $data) {
			$data->eStructure = clone $data->eStructure;
			$data->eStructure['type'] = \structure\Structure::AMAP;
		};

		$this->setCampaigns(0);

		$document = $this->renderCampaigns([], $header, $asAmap, new \AmapTemplate());

		$this->assertTrue(str_contains($document->querySelector('.util-start-poster')->textContent, 'aux adhérents d\'un contrat'), 'l\'affiche d\'une AMAP ne parle pas de ses adhérents');
		$this->assertEquals(1, $document->querySelectorAll('.util-start-poster '.$this->getCampaignCreate())->length, 'l\'affiche d\'une AMAP ne porte pas la création');
		$this->assertFalse(str_contains($header, 'createSelect'), 'la tête d\'une AMAP sans campagne garde la création');

		$this->setCampaigns(1);

		$document = $this->renderCampaigns([], $header, $asAmap, new \AmapTemplate());

		$this->assertEquals(0, $document->querySelectorAll('.util-start-poster, .util-page-gestures')->length, 'une AMAP qui a une campagne garde l\'affiche, ou une barre');
		$this->assertEquals(1, substr_count($header, 'createSelect'), 'la tête d\'une AMAP perd la création');

	}

	/** Les campagnes de la structure ne sont plus que celles-ci. */
	private function setCampaigns(int $number): void {

		\selling\Campaign::model()
			->whereStructure($this->eStructure)
			->delete();

		for($i = 0; $i < $number; $i++) {

			// Sans build(), qui vérifierait un contenu d'éditeur et une date de programmation que la liste ne lit pas
			\selling\CampaignLib::create(new \selling\Campaign([
				'structure' => $this->eStructure,
				'source' => \selling\Campaign::ALL,
				'to' => ['client@example.org'],
				'subject' => 'Campagne du décor '.$i,
				'content' => '<p>Bonjour</p>',
				'scheduledAt' => \Clock::datetime()
			]));

		}

	}

	private function getCampaignCreate(): string {
		return 'a[href="/selling/campaign:createSelect?id='.$this->eStructure['id'].'"]';
	}

	private function renderCampaigns(array $query, ?string &$header = NULL, ?\Closure $change = NULL, \Template $template = new \StructureTemplate()): \Dom\HTMLDocument {
		return $this->render('selling/campaign', '/ferme/{id}/campagnes', $query, $header, $change, $template);
	}

	/** Six contacts, dont chaque critère sépare au moins un : la boutique et le groupe de clients qui servent de critères. */
	private function createContacts(): array {

		$this->createContact('inscrit', ['newsletter' => TRUE, 'optIn' => TRUE]);
		$this->createContact('simple');
		$this->createContact('refus', ['newsletter' => TRUE, 'optIn' => FALSE]);

		$eShop = $this->getShop();
		$eCustomerGroup = $this->getCustomerGroup();

		$this->createCustomer('groupe', \selling\Customer::PRIVATE, [$eCustomerGroup['id']]);
		$this->createCustomer('pro', \selling\Customer::PRO);

		$this->createSale($this->createCustomer('boutique', \selling\Customer::PRIVATE), ['shop' => $eShop]);

		return [$eShop, $eCustomerGroup];

	}

	private function createContact(string $name, array $properties = []): void {

		// Sans build() : le consentement est écrit par la personne qui répond, pas par le formulaire
		$eContact = new Contact($properties + [
			'structure' => $this->eStructure,
			'email' => 'zztest-'.$name.'@example.org',
			'newsletter' => FALSE,
		]);

		Contact::model()->insert($eContact);

	}

	/** Un client, dont `CustomerLib::create()` crée le contact. */
	private function createCustomer(string $name, string $type, array $groups = []): \selling\Customer {

		// Sans build() : seuls comptent l'adresse, le type et le groupe
		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => $type,
			'destination' => \selling\Customer::COLLECTIVE,
			'name' => 'Client '.$name,
			'email' => 'zztest-'.$name.'@example.org',
			'groups' => $groups,
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	private function renderContacts(array $query, ?string &$header = NULL, ?\Closure $change = NULL, \Template $template = new \StructureTemplate()): \Dom\HTMLDocument {
		return $this->render('mail/index', '/ferme/{id}/contacts', $query, $header, $change, $template);
	}

	/** Le corps que la vue rend à l'administrateur, et la tête qu'elle laisse au gabarit. `$change` retouche la donnée de la page. */
	private function render(string $request, string $route, array $query, ?string &$header, ?\Closure $change = NULL, \Template $template = new \StructureTemplate()): \Dom\HTMLDocument {

		$query = ['id' => (string)$this->eStructure['id']] + $query;
		$data = $this->replay($request, $route, $query);

		if($change !== NULL) {
			$change($data);
		}

		$view = $this->getView($request, $route);
		$template->setData($data);

		// La vue relit l'adresse, que le rejeu a rendue à ce qu'elle était
		$getInitial = $_GET;
		$_GET = $query;

		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {
			$body = ob_get_clean();
			$_GET = $getInitial;
		}

		$header = $template->mainTitle;

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$body.'</body></html>', LIBXML_NOERROR);

	}

	/** Ce que la page prépare pour l'administrateur de la structure. */
	private function replay(string $request, string $route, array $query): \stdClass {

		$thrown = $this->replayPage($request, $route, 'GET', $this->getAdmin(), $query);
		$this->openStructure($this->eStructure);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception($route.' ne s\'ouvre pas : '.$this->describeThrown($thrown));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	/** Les contacts du décor que la liste montre. */
	private function getListed(\Dom\HTMLDocument $document): array {
		return $this->getNames(array_map(fn(\Dom\Element $node) => $node->textContent, iterator_to_array($document->querySelectorAll('.contact-item-email'), FALSE)));
	}

	/** Les adresses que rend le bouton de récupération de la barre, demandées à l'adresse qu'il porte. */
	private function getExported(\Dom\HTMLDocument $document): array {

		$url = $document->querySelector('.util-page-gestures #contact-export-link')->getAttribute('data-ajax');

		$this->assertEquals('/mail/contact:export', parse_url($url, PHP_URL_PATH));

		return $this->getNames($this->replay('mail/contact', 'export', $this->getQuery($url))->cContact->getColumn('email'));

	}

	/** Le titre du bloc que la récupération des adresses pose dans la page. */
	private function getExportTitle(array $query, ?\Closure $change = NULL): string {

		$data = $this->replay('mail/contact', 'export', $query);

		if($change !== NULL) {
			$change($data);
		}

		$view = $this->getView('mail/contact', 'export');
		$template = new \AjaxTemplate();
		$template->setData($data);

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		foreach($template->formatInstructions() as [, $selector, $calls]) {

			if($selector === '#contact-export') {
				return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$calls[0][1][0].'</body></html>', LIBXML_NOERROR)->querySelector('h3')->textContent;
			}

		}

		throw new \Exception('la récupération ne pose aucune adresse dans la page');

	}

	private function getNames(array $emails): array {

		$names = array_map(fn(string $email) => preg_replace('/^zztest-(.+)@example\.org$/', '$1', $email), $emails);
		sort($names);

		return $names;

	}

	/** @return array<string, array> Les critères que laisse la croix de chaque jeton, par son libellé. */
	private function getTokens(\Dom\HTMLDocument $document): array {

		$tokens = [];

		foreach($document->querySelectorAll('.util-page-gestures .util-omnibox-field .util-omnibox-token') as $token) {
			$tokens[$token->textContent] = $this->getQuery($token->getAttribute('href'));
		}

		return $tokens;

	}

	private function getQuery(string $url): array {

		parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);

		return $query;

	}

}
?>
