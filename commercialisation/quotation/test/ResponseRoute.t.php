<?php
namespace quotation;

require_once __DIR__.'/QuotationBaseFixture.php';

/**
 * Le décor des tests qui jouent les routes de la page publique d'un réseau, `/reseau/{fqn}/releves-de-prix`.
 *
 * Le réseau est G3 de `structure\FixtureLib`. Ses relevés et une collecte ouverte se posent dans
 * la transaction de chaque méthode, annulée en `tearDown()` : la page publique ne rend ni grille ni
 * étape hors d'une collecte ouverte, donc chaque méthode part de son lien.
 *
 * Les six filières de Ouvretaferme se posent dans la même transaction quand la base ne les porte pas
 * (`QuotationBaseFixture`) : la grille d'une collecte et le catalogue du réseau se rangent par filière.
 *
 * Classe abstraite, que l'exécuteur saute.
 */
abstract class ResponseRouteTest extends \dev\TransactionTest {

	use QuotationBaseFixture;

	/** La collecte ouverte dont chaque méthode emprunte le lien. */
	protected Collect $eCollect;

	/** La vue demandée par la dernière `ViewAction` de `callRoute()`, `NULL` pour celle de la page. */
	protected ?string $viewPath = NULL;

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Feature::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->seedSectorsBase();

		$this->forgetMemoization();

		$eFeature = \structure\FeatureLib::readByStructure($this->getNetwork());
		$eFeature['hasQuotation'] = TRUE;

		\structure\FeatureLib::update($eFeature, ['hasQuotation']);

		$this->eCollect = new Collect([
			'community' => $this->getNetwork(),
			'name' => 'zzTest agribiovar',
			'endsAt' => date('Y-m-d', \Clock::shift('+10 days')),
		]);

		CollectLib::create($this->eCollect);

		$this->forgetMemoization();

	}

	public function tearDown(): void {

		ResponseLib::clearPending($this->getNetwork());

		parent::tearDown();

		$this->forgetMemoization();

	}

	/**
	 * Le membre en ligne, les productions et les fonctionnalités sont mémoïsés par processus : sans
	 * cette purge, une écriture de la transaction resterait invisible, ou survivrait à son annulation.
	 */
	protected function forgetMemoization(): void {

		foreach([\structure\Structure::class, \structure\ConfigurationLib::class, \structure\FeatureLib::class, \structure\MemberLib::class] as $class) {

			foreach(new \ReflectionClass($class)->getProperties(\ReflectionProperty::IS_STATIC) as $property) {

				if($property->getDeclaringClass()->getName() === $class and $property->hasDefaultValue()) {
					$property->setValue(NULL, $property->getDefaultValue());
				}

			}

		}

		ReferenceLib::forgetCommunities();

	}

	protected function getNetwork(): \structure\Structure {
		return \structure\StructureLib::getById(\structure\FixtureLib::G3);
	}

	/**
	 * L'adresse de la collecte ouverte, ou celle d'une action, qui reçoit la collecte par son
	 * formulaire (`getCollectPost()`).
	 */
	protected function getPath(string $suffix = ''): string {

		$path = 'reseau/'.\structure\CommunityLib::getByStructure($this->getNetwork())['fqn'].'/releves-de-prix';

		return ($suffix === '') ? $path.'/'.$this->eCollect['hash'] : $path.$suffix;

	}

	protected function getCollectPost(): array {
		return ['collect' => $this->eCollect['hash']];
	}

	/** La page du membre, et ses adresses. */
	protected function getMemberPath(string $suffix = ''): string {
		return 'groupe/'.\structure\FixtureLib::G3.'/releves-de-prix'.$suffix;
	}

	protected function getUser(string $email): \user\User {
		return \user\UserLib::getByEmail($email);
	}

	/**
	 * Une route jouée comme `HttpRoute` la résout, forme de `structure\CommunityAddressTest::callRoute()`.
	 * Rend la classe de l'action levée, avec les données de la vue pour une `ViewAction` et l'adresse
	 * pour une redirection, temporaire ou permanente.
	 *
	 * @return array{0: string, 1: mixed}
	 */
	protected function callRoute(string $method, string $path, \user\User $eUser, array $get = [], array $post = []): array {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		\user\ConnectionLib::setOnline($eUser);

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [$get, $post, $get + $post];

		$data = new \stdClass();
		$data->eUserOnline = $eUser;

		// Une action de page (`structure/invite:doJoin`) n'a pas de route : `getPages()` la résout.
		$pages = (str_starts_with($path, 'reseau/') or str_starts_with($path, 'groupe/') or str_starts_with($path, 'ferme/'))
			? \Route::getCompatiblePages($path)
			: new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $path);

		try {
			\Page::execute($pages, $data);
			return ['aucune action', NULL];
		} catch(\ViewAction $action) {
			$this->viewPath = new \ReflectionProperty(\ViewAction::class, 'path')->getValue($action);
			return [\ViewAction::class, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)];
		} catch(\RedirectAction|\PermanentRedirectAction $action) {
			return [get_class($action), new \ReflectionProperty($action, 'url')->getValue($action)];
		} catch(\FailAction $action) {

			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);

			return [\FailAction::class, is_string($fail) ? $fail : $fail->format()[0][0]];

		} catch(\Action $action) {
			return [get_class($action), NULL];
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline(new \user\User());
			$this->forgetMemoization();
		}

	}

	protected function addMembership(string $email, int $structure, string $role): void {

		$eStructure = $this->getFarm($structure);

		\structure\MemberLib::create(new \structure\Member([
			'user' => $this->getUser($email),
			'structure' => $eStructure,
			'role' => \structure\RoleLib::getOne($eStructure, $role),
			'status' => \structure\Member::IN,
		]));

		$this->forgetMemoization();

	}

	/** Sept légumes et un fruit de saison toute l'année : la grille est la même quel que soit le mois. */
	protected function seedGrid(): void {

		foreach(range(1, 7) as $rank) {
			$this->createQuotationBase('zzTest légume '.$rank.' de la grille', range(1, 12), Sector::VEGETABLE);
		}

		$this->createQuotationBase('zzTest fruit de la grille', range(1, 12), Sector::FRUIT);

	}

	/** Une cotation dans une filière propre au réseau, qui n'est liée à aucun atelier. */
	protected function createQuotationNetwork(\structure\Structure $eStructureCommunity): Quotation {

		$eSector = new Sector([
			'community' => $eStructureCommunity,
			'sector' => NULL,
			'name' => 'zzTest viande '.uniqid(),
			'production' => new \reference\Production(),
		]);

		// Sans build() : il jugerait le nom saisi, que le test fixe à une valeur valide
		SectorLib::create($eSector);

		$eQuotation = new Quotation([
			'community' => $eStructureCommunity,
			'sector' => $eSector,
			'plant' => new \reference\Plant(),
			'name' => 'zzTest agneau '.uniqid(),
			'unit' => \product\Unit::model()
				->select(['id', 'fqn'])
				->whereStructure(NULL)
				->whereFqn('kg')
				->get(),
			'seasonMonths' => range(1, 12),
		]);

		// Sans build() : il jugerait le nom et l'unité saisis, que le test fixe à des valeurs valides
		QuotationLib::create($eQuotation);

		return $eQuotation;

	}

	/** Les cotations que la collecte demande. */
	protected function getGrid(): \Collection {
		return ResponseLib::getQuotations($this->getNetwork(), new Response(), CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id']));
	}

	protected function getFarm(int $structure = \structure\FixtureLib::F1): \structure\Structure {
		return \structure\StructureLib::getById($structure);
	}

	/**
	 * Un atelier de la ferme : celui de maraichage la fait coter (`Structure::acceptQuotation()`), sans quoi la
	 * collecte ne l'attend pas.
	 */
	protected function addProduction(int $structure = \structure\FixtureLib::F1, string $fqn = 'maraichage', string $organic = \structure\Production::NO): bool {

		$fw = new \FailWatch();

		$eProduction = new \structure\Production(['structure' => new \structure\Structure(['id' => $structure])]);
		$eProduction->build(\structure\ProductionLib::getPropertiesCreate(), ['fqn' => $fqn, 'organic' => $organic], new \PropertyList('create'));

		if($this->assertTrue($fw->ok(), 'l\'atelier '.$fqn.' se construit') === FALSE) {
			return FALSE;
		}

		\structure\ProductionLib::create($eProduction);

		$this->forgetMemoization();

		return TRUE;

	}

	/**
	 * Une base de dev copiée de la production donne aux fermes du décor des ateliers que le décor ne pose pas : le cas
	 * qui en veut une sans atelier les retire dans sa transaction.
	 */
	protected function removeProductions(int $structure): void {

		\structure\ProductionLib::deleteCache($this->getFarm($structure));

		foreach(\structure\ProductionLib::getByStructure($this->getFarm($structure)) as $eProduction) {
			\structure\ProductionLib::delete($eProduction);
		}

		$this->forgetMemoization();

	}

	protected function removePrices(int $structure = \structure\FixtureLib::F1): void {

		foreach(Suggestion::model()->select(['id'])->whereStructure($structure)->getCollection() as $eSuggestion) {
			SuggestionLib::delete($eSuggestion);
		}

	}

	/** Les ateliers en cours de la ferme, avec leur mode de production. */
	protected function getProductions(int $structure): array {

		$productions = \structure\Production::model()
			->select(['fqn', 'organic'])
			->whereStructure($structure)
			->whereStatus(\structure\Production::ACTIVE)
			->getCollection()
			->getColumn('organic', 'fqn');

		ksort($productions);

		return $productions;

	}

	/** La ferme suivie de sa réponse à la collecte, telle que son administrateur la lit sur la page du réseau. */
	protected function isAnswered(\user\User $eUser, int $structure): bool {

		$cCollect = new \Collection([$this->eCollect['id'] => CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id'])]);

		CollectLib::fillAnswersUser($cCollect, CollectLib::getStructuresUser($this->getNetwork(), $eUser));

		$cStructureConcerned = $cCollect->first()['cStructureConcerned'];

		return ($cStructureConcerned->offsetExists($structure) and $cStructureConcerned[$structure]['answered']);

	}

	protected function countResponses(): int {
		return Response::model()->whereCommunity($this->getNetwork())->count();
	}

	/** Les prix en cours de la ferme, par case de la grille. */
	protected function getOpenPrices(int $structure = \structure\FixtureLib::F1): array {

		$cSuggestion = Suggestion::model()
			->select(['quotation', 'type', 'price'])
			->whereStructure($structure)
			->whereStartsAt('<=', \Clock::date())
			->whereEndsAt('>=', \Clock::date())
			->getCollection();

		$prices = [];

		foreach($cSuggestion as $eSuggestion) {
			$prices[$eSuggestion['quotation']['id'].'_'.$eSuggestion['type']] = (float)$eSuggestion['price'];
		}

		ksort($prices);

		return $prices;

	}

	/** Une page publique du réseau, telle que ce lecteur la lit, avec ce que la page a préparé. */
	protected function openPublic(string $path, \user\User $eUser, array $get = []): array {

		[$action, $data] = $this->callRoute('GET', $path, $eUser, $get);

		if($this->assertEquals(\ViewAction::class, $action, 'la page publique s\'ouvre') === FALSE) {
			return [NULL, ''];
		}

		$view = $this->getView('quotation/response', '/reseau/{fqn}/releves-de-prix/{hash}');

		$template = new \BaseTemplate();
		$template->setData($data);

		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {
			$page = ob_get_clean();
		}

		return [$data, $page];

	}

	/** La page de la collecte, telle que ce lecteur la lit. */
	protected function renderPage(\user\User $eUser, array $get = []): string {
		return $this->openPublic($this->getPath(), $eUser, $get)[1];
	}

	/** La grille rendue puis envoyée avec ces prix. */
	protected function sendPrices(string $email, array $prices): array {

		$form = $this->getForm($this->renderPage($this->getUser($email)), 'doPrices');

		return $this->callRoute('POST', $this->getPath(':doPrices'), $this->getUser($email), [], ['price' => $prices] + $form);

	}

	protected function renderStep(string $email, int $structure): string {
		return $this->renderPage($this->getUser($email), ['step' => 'structure', 'structure' => (string)$structure]);
	}

	/** L'étape « Votre ferme » rendue puis envoyée avec ces réponses. */
	protected function sendStep(string $email, int $structure, array $values): array {

		$form = $this->getForm($this->renderStep($email, $structure), 'doStructure');

		return $this->callRoute('POST', $this->getPath(':doStructure'), $this->getUser($email), [], $values + $form);

	}

	protected function updateConsent(int $structure, ?bool $consent): void {

		$eStructure = new \structure\Structure(['id' => $structure, 'consentData' => $consent]);
		\structure\StructureLib::update($eStructure, ['consentData']);

	}

	/**
	 * Les champs du formulaire que la page rend pour cette action, tels qu'un navigateur les envoie sans y toucher :
	 * champ caché et champ vide compris.
	 */
	protected function getForm(string $page, string $action): array {

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8" ?>'.$page, LIBXML_NOERROR | LIBXML_NOWARNING);

		$form = array_find(
			iterator_to_array($document->getElementsByTagName('form')),
			fn(\DOMElement $form) => str_ends_with($form->getAttribute('data-ajax-form'), ':'.$action)
		);

		if($this->assertTrue($form !== NULL, 'la page porte le formulaire '.$action) === FALSE) {
			return [];
		}

		$fields = [];

		foreach($form->getElementsByTagName('input') as $input) {

			if(
				$input->getAttribute('name') !== '' and
				(in_array($input->getAttribute('type'), ['radio', 'checkbox'], TRUE) === FALSE or $input->hasAttribute('checked'))
			) {
				$fields[$input->getAttribute('name')] = $input->getAttribute('value');
			}

		}

		foreach($form->getElementsByTagName('select') as $select) {

			$options = iterator_to_array($select->getElementsByTagName('option'));
			$selected = array_find($options, fn(\DOMElement $option) => $option->hasAttribute('selected')) ?? $options[0];

			$fields[$select->getAttribute('name')] = $selected->getAttribute('value');

		}

		parse_str(http_build_query($fields), $post);

		return $post;

	}

}
?>
