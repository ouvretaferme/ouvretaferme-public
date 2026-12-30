<?php
namespace amap;

/**
 * Deux gestes simultanés sur la charte d'une AMAP ou sur une ligne de liste d'attente : la garde de
 * chacun se juge sur l'état que l'autre vient d'écrire, jamais sur celui que sa page avait lu.
 *
 * Ce qui s'y prouve :
 * 1. le texte de la charte ne se vide pas sous l'interrupteur allumé quand le PDF vient d'être retiré
 *    entre la lecture de la page et son jugement (`doUpdateCharter`, option `lock`) ;
 * 2. le PDF ne se retire pas quand le texte vient d'être vidé depuis que l'élément a été lu
 *    (`ConfigurationLib::deleteCharterFile()`) ;
 * 3. quitter la liste ne recouvre pas la place proposée entre-temps ;
 * 4. refuser la place ne recouvre ni la souscription signée entre-temps, ni la sortie que la tâche du
 *    matin vient d'écrire, et la place ne s'annonce pas une seconde fois ;
 * 5. la signature ne recouvre pas le refus écrit entre la lecture de la ligne et sa prise.
 *
 * La course se joue sur la connexion du test, dont la transaction annulée porte tout le décor : une
 * seconde connexion ne verrait pas ses lignes. L'autre geste s'écrit donc après la lecture de l'élément
 * et avant l'appel qui le juge, par le crochet `applyElement()` de la page ou entre deux appels du Lib.
 *
 * Lancement : dev/test package=amap file=CharterWaitingLock
 */
class CharterWaitingLockTest extends SubscriptionFixtureTest {

	const CHARTER = '<p>Chaque adhérent assure au moins deux permanences par saison.</p>';

	// Un hash qu'aucun fichier ne porte : seul le champ de la configuration compte ici.
	const FILE = 'zzzzzzzzzzzzzzzzzzzf';

	public function testTheCharterIsNotEmptiedWhileItsPdfIsRemoved(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amap);

		$this->configureCharter($eStructure, self::CHARTER, self::FILE);

		// L'autre requête retire le PDF, permis puisque le texte porte encore la charte.
		$outcome = $this->duringCharterPage(
			function() use($eStructure) {

				$fw = new \FailWatch();

				ConfigurationLib::deleteCharterFile(ConfigurationLib::readByStructure($eStructure));

				$this->assertTrue($fw->ok(), 'témoin : le PDF ne se retire pas à côté du texte');

			},
			fn() => $this->executePage('amap/configuration:doUpdateCharter', [
				'amap' => $eStructure['id'],
				'charter' => ''
			])
		);

		$eConfiguration = $this->read($eStructure);

		$this->assertEquals([\FailAction::class, 'Configuration::charter.required'], $outcome, 'le texte se vide sur le PDF que la page avait lu');
		$this->assertTrue($eConfiguration['charter'] !== NULL, 'la case de la charte reste allumée sans charte à lire');
		$this->assertEquals(NULL, $eConfiguration['charterFile'], 'témoin : le PDF de l\'autre requête n\'est pas retiré');

	}

	public function testThePdfIsNotRemovedWhileTheTextIsEmptied(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amap);

		$this->configureCharter($eStructure, self::CHARTER, self::FILE);

		$eConfigurationRead = ConfigurationLib::readByStructure($eStructure);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/configuration:doUpdateCharter', [
			'amap' => $eStructure['id'],
			'charter' => ''
		]), 'témoin : le texte ne se vide pas à côté du PDF');

		$fw = new \FailWatch();

		ConfigurationLib::deleteCharterFile($eConfigurationRead);

		$eConfiguration = $this->read($eStructure);

		$this->assertTrue($fw->ko(), 'le PDF se retire sur le texte lu avant qu\'il ne se vide');
		$this->assertEquals(self::FILE, $eConfiguration['charterFile'], 'la case de la charte reste allumée sans charte à lire');
		$this->assertEquals(NULL, $eConfiguration['charter'], 'témoin : le texte de l\'autre requête n\'est pas vidé');

	}

	public function testLeavingDoesNotOverwriteAnOffer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eCustomer] = $this->waitingScene();

		$eContractWaitingRead = ContractWaitingLib::getActiveByContractAndCustomer($eContract, $eCustomer);

		$this->offerPlace($eContractWaitingRead);

		$this->assertFalse(ContractWaitingLib::leave($eContractWaitingRead), 'la sortie passe sur l\'inscription lue avant l\'offre');
		$this->assertEquals(ContractWaiting::OFFERED, ContractWaitingLib::getById($eContractWaitingRead['id'])['status'], 'la sortie recouvre la place proposée');

	}

	public function testDecliningDoesNotOverwriteASignature(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eCustomer] = $this->waitingScene();

		$eContractWaitingRead = $this->offerPlace(ContractWaitingLib::getActiveByContractAndCustomer($eContract, $eCustomer));

		ContractWaitingLib::take($eContract, $eCustomer);

		$this->assertFalse(ContractWaitingLib::decline($eContractWaitingRead), 'le refus passe sur l\'offre lue avant la signature, et annonce la place');
		$this->assertEquals(ContractWaiting::TAKEN, ContractWaitingLib::getById($eContractWaitingRead['id'])['status'], 'le refus recouvre la souscription signée');

	}

	public function testDecliningDoesNotOverwriteTheMorningExpiry(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eCustomer] = $this->waitingScene();

		$eContractWaitingRead = $this->offerPlace(ContractWaitingLib::getActiveByContractAndCustomer($eContract, $eCustomer));

		$this->assertEquals('2026-06-08', $eContractWaitingRead['offeredUntil'], 'témoin : l\'offre ne court pas sept jours');

		$this->setClock('2026-06-09 08:00:00');

		ContractWaitingLib::expire();

		$this->assertEquals(ContractWaiting::EXPIRED, ContractWaitingLib::getById($eContractWaitingRead['id'])['status'], 'témoin : la tâche du matin ne sort pas l\'offre échue');

		$this->setClock('2026-06-09 08:01:00');

		$this->assertFalse(ContractWaitingLib::decline($eContractWaitingRead), 'le refus passe sur l\'offre lue avant l\'échéance, et annonce la place une seconde fois');
		$this->assertEquals(ContractWaiting::EXPIRED, ContractWaitingLib::getById($eContractWaitingRead['id'])['status'], 'le refus recouvre la sortie de la tâche du matin');

	}

	public function testTakingDoesNotOverwriteADecline(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eCustomer] = $this->waitingScene();

		$eContractWaitingRead = $this->offerPlace(ContractWaitingLib::getActiveByContractAndCustomer($eContract, $eCustomer));

		$this->assertTrue(ContractWaitingLib::decline(ContractWaitingLib::getById($eContractWaitingRead['id'])), 'témoin : l\'offre ne se refuse pas');

		$this->assertFalse(ContractWaitingLib::takeWaiting($eContractWaitingRead), 'la signature prend la ligne lue avant le refus');
		$this->assertEquals(ContractWaiting::DECLINED, ContractWaitingLib::getById($eContractWaitingRead['id'])['status'], 'la signature recouvre le refus');

	}

	/**
	 * La charte posée en entier. Sans `build()` : l'état de départ ne passe par aucun geste éprouvé ici,
	 * et le hash du PDF est posé sans fichier, que `CharterLib` aurait écrit. Le texte passe par la
	 * conversion de l'éditeur, comme `build()` l'aurait fait.
	 */
	private function configureCharter(\structure\Structure $eStructure, string $charter, string $charterFile): void {

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);

		$eConfiguration['features'] = ['form', 'charter'];
		$eConfiguration['formFields'] = [MembershipRequest::FIELD_CHARTER];
		$eConfiguration['charter'] = new \editor\XmlLib()->fromHtml($charter);
		$eConfiguration['charterFile'] = $charterFile;

		ConfigurationLib::update($eConfiguration, ['features', 'formFields', 'charter', 'charterFile']);

		$this->forgetSeed();

	}

	private function read(\structure\Structure $eStructure): Configuration {

		$this->forgetSeed();

		return ConfigurationLib::readByStructure($eStructure);

	}

	/**
	 * Joue `$route` sur la page des réglages, `$concurrent` écrit entre la lecture de l'élément par la
	 * page et le jugement de sa garde, dans le crochet `applyElement()` de la page elle-même, rendu
	 * ensuite : la page est chargée une fois par processus et sert aux méthodes suivantes.
	 */
	private function duringCharterPage(\Closure $concurrent, \Closure $route): array {

		$path = \Package::getFileFromUri('amap/configuration', 'page');
		\Page::includeFile($path);

		$pages = new \ReflectionProperty(\Page::class, 'pages')->getValue();

		$configurationPage = NULL;

		foreach($pages[$path] as $page) {

			if($page['name'] === 'doUpdateCharter') {
				$configurationPage = $this->getModulePage($page['create']);
			}

		}

		$this->assertTrue($configurationPage instanceof ConfigurationPage, 'témoin : la route doUpdateCharter n\'est pas trouvée');

		if($configurationPage === NULL) {
			return [];
		}

		$applyElement = new \ReflectionProperty(\ModulePage::class, 'applyElement');
		$applyElementInitial = $applyElement->getValue($configurationPage);

		$configurationPage->applyElement(function($data, Configuration $e) use($applyElementInitial, $concurrent) {
			$applyElementInitial->call($this, $data, $e);
			$concurrent();
		});

		try {
			return $route();
		} finally {
			$applyElement->setValue($configurationPage, $applyElementInitial);
		}

	}

	/** La page à laquelle une route enregistrée est liée, en descendant les closures qui l'enveloppent. */
	private function getModulePage(\Closure $closure): ?\ModulePage {

		$reflection = new \ReflectionFunction($closure);

		if($reflection->getClosureThis() instanceof \ModulePage) {
			return $reflection->getClosureThis();
		}

		foreach($reflection->getStaticVariables() as $variable) {

			if($variable instanceof \Closure) {

				$modulePage = $this->getModulePage($variable);

				if($modulePage !== NULL) {
					return $modulePage;
				}

			}

		}

		return NULL;

	}

	/**
	 * Un contrat complet, sa place tenue par Odile, et Lison inscrite sur sa liste ; le contrat passe
	 * ensuite à deux places, qui en libère une à proposer.
	 */
	private function waitingScene(): array {

		$this->setClock('2026-06-01 10:00:00');

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->connect(self::USER);

		$eConfiguration = ConfigurationLib::readByStructure($eStructureAmap);
		$eConfiguration['features'] = [];
		ConfigurationLib::update($eConfiguration, ['features']);
		$this->forgetSeed();

		$eCustomer = $this->customer($eStructureAmap, 'Lison', $this->getUser($this->userEmployee));

		$this->connect($this->userProducer);
		$this->tune($eContract, ['places' => 1]);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Odile'), $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userEmployee);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/contractWaiting:doCreate', ['contract' => $eContract['id']]), 'témoin : Lison ne s\'inscrit pas sur la liste');

		$this->connect($this->userProducer);
		$this->tune($eContract, ['places' => 2]);

		return [ContractLib::getById($eContract['id']), $eCustomer];

	}

	/** La place proposée par le producteur, relue comme la carte de l'adhérent la lit. */
	private function offerPlace(ContractWaiting $eContractWaiting): ContractWaiting {

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/contractWaiting:doOffer', ['id' => $eContractWaiting['id']]), 'témoin : la place ne se propose pas');

		return ContractWaitingLib::getById($eContractWaiting['id']);

	}

}
?>
