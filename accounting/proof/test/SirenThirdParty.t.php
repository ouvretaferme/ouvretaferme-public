<?php
namespace proof;

/**
 * Dans « Corriger le justificatif », le SIREN tapé propose les tiers de la structure dont le SIREN commence
 * par ces chiffres (`proof:querySiren`), une ligne par tiers, sans rien écrire. Un numéro à clé fausse et
 * celui de la structure ne proposent aucun tiers et le disent. Le tiers choisi porte son SIREN, qui remplit
 * le champ SIREN vide ; l'enregistrement écrit ensuite le tiers et le SIREN tels que postés, même quand le
 * tiers porte un autre SIREN, que l'écran reçoit pour dire l'écart. Depuis la fiche, où le SIREN se saisit sans champ Tiers à côté, le seul tiers
 * du SIREN est proposé par « Retenir » (`ProofLib::getThirdPartyRetained()`).
 *
 * Le SIREN de la structure, celui de son SIRET ou de son numéro de TVA, ne désigne ni le tiers d'une pièce ni le
 * vendeur d'une facture reçue, même porté par un tiers.
 *
 * Lancement : dev/test package=proof file=SirenThirdParty
 */
class SirenThirdPartyTest extends ProofFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->connectAuthor();

	}

	public function testASingleThirdPartyIsProposed(): void {

		$siren = $this->getSiren();
		$eThirdParty = $this->createThirdPartyByName('Fournil des Sirènes '.uniqid(), $siren);

		$eProof = $this->depositEmpty();

		$results = $this->query($eProof, $siren);

		$this->assertEquals(1, count($results), 'le SIREN propose une ligne');
		$this->assertEquals($eThirdParty['id'], $results[0]['value'], 'celle du tiers qui le porte');
		$this->assertEquals($siren, $results[0]['itemText'], 'qui garde le SIREN dans le champ');
		$this->assertEquals($eThirdParty['id'], $results[0]['thirdParty']['value'], 'et porte de quoi remplir le champ Tiers');

		$results = $this->query($eProof, substr($siren, 0, 3).' '.substr($siren, 3, 3).' '.substr($siren, 6));

		$this->assertEquals([$eThirdParty['id']], array_column($results, 'value'), 'le SIREN recopié avec ses espaces propose le même tiers');

		$results = $this->query($eProof, substr($siren, 0, 8));

		$this->assertTrue(in_array($eThirdParty['id'], array_column($results, 'value')), 'le début du SIREN le propose déjà');

		$this->assertEquals($eThirdParty['id'], MatchLib::getThirdParty($this->setRead($eProof, $siren), $this->eStructure)['id'], 'c\'est celui que la lecture reconnaît pour ce SIREN');

		$this->assertTrue($this->reload($eProof)['thirdParty']->empty(), 'la recherche n\'écrit rien sur le justificatif');

	}

	public function testASirenCarriedBySeveralThirdPartiesProposesEachOfThem(): void {

		$siren = $this->getSiren();
		$eThirdParty = $this->createThirdPartyByName('Fournil des Sirènes '.uniqid(), $siren);
		$eThirdPartySiret = $this->createThirdPartyByName('Fournil des Sirènes bis '.uniqid(), siret: $siren.'00017');

		$results = $this->query($this->depositEmpty(), $siren);

		$this->assertEquals([$eThirdParty['id'], $eThirdPartySiret['id']], array_column($results, 'value'), 'une ligne par tiers, celui du SIRET compris, triées par nom');
		$this->assertEquals([$siren, $siren], array_column($results, 'itemText'), 'chacune garde le même SIREN dans le champ');

	}

	public function testASirenCarriedByNoThirdPartyProposesNothing(): void {

		$this->assertEquals([], $this->query($this->depositEmpty(), $this->getSiren()), 'aucun tiers, aucune ligne');

	}

	public function testASirenWithAWrongKeyIsSaidIncorrect(): void {

		$siren = $this->getSiren();
		$this->createThirdPartyByName('Fournil des Sirènes '.uniqid(), $siren);

		$sirenWrong = $this->getSirenWrong($siren);

		$this->assertTrue(\taxReturn\TaxReturnLib::checkSirenKey($sirenWrong) === FALSE, 'contrôle du décor : la clé du numéro est fausse');

		$eProof = $this->depositEmpty();

		$results = $this->query($eProof, $sirenWrong);

		$this->assertEquals(1, count($results), 'le numéro à clé fausse ne propose qu\'une ligne');
		$this->assertEquals('disabled', $results[0]['type'], 'qui ne se choisit pas');

		$action = $this->runPage('doComplete', 'POST', [
			'id' => (string)$eProof['id'],
			'origin' => 'proof',
			'siren' => $sirenWrong,
		], 'proof/proof');

		$this->assertTrue($action instanceof \FailAction, 'l\'enregistrement le refuse');

		$fw = \Closure::bind(fn() => $this->fail, $action, \FailAction::class)();

		$this->assertTrue($fw->has('Proof::siren.key'), 'par l\'étape de la clé, qui s\'affiche au champ SIREN');

	}

	public function testTheSirenOfTheStructureProposesNoThirdParty(): void {

		$sirenStructure = $this->getSiren();
		$eThirdParty = $this->createThirdPartyByName('Structure elle-même '.uniqid(), $sirenStructure);
		$eProof = $this->depositEmpty();

		foreach(self::getStructureNumbers($sirenStructure) as $case => [$siret, $vatNumber]) {

			$this->setStructureNumbers($siret, $vatNumber);

			$results = $this->query($eProof, $sirenStructure);

			$this->assertEquals(1, count($results), $case.' : le SIREN de la structure ne propose qu\'une ligne, même porté par un tiers');
			$this->assertEquals('disabled', $results[0]['type'] ?? NULL, $case.' : qui ne se choisit pas');

		}

		$this->setStructureNumbers(NULL, NULL);

		$this->assertEquals([$eThirdParty['id']], array_column($this->query($eProof, $sirenStructure), 'value'), 'ni SIRET ni numéro de TVA enregistré : le tiers du SIREN est proposé');

	}

	/** Une structure qui a changé de société garde parfois l'ancien numéro de TVA : les deux SIREN sont les siens. */
	public function testASiretAndAVatNumberThatDifferBothDesignateTheStructure(): void {

		$sirenSiret = $this->getSiren();
		$sirenVatNumber = $this->getSiren();
		$sirenOther = $this->getSiren();

		$this->createThirdPartyByName('Structure au SIRET '.uniqid(), $sirenSiret);
		$this->createThirdPartyByName('Structure au numéro de TVA '.uniqid(), $sirenVatNumber);
		$eThirdPartyOther = $this->createThirdPartyByName('Fournil des Sirènes '.uniqid(), $sirenOther);

		$this->setStructureNumbers($sirenSiret.'00017', ReadLib::getVatNumberBySiren($sirenVatNumber));

		$eProof = $this->depositEmpty();

		$this->assertEquals(['disabled'], array_column($this->query($eProof, $sirenSiret), 'type'), 'le SIREN du SIRET ne propose aucun tiers');
		$this->assertEquals(['disabled'], array_column($this->query($eProof, $sirenVatNumber), 'type'), 'celui du numéro de TVA non plus');
		$this->assertEquals([$eThirdPartyOther['id']], array_column($this->query($eProof, $sirenOther), 'value'), 'une autre entreprise est proposée');

	}

	public function testTheSirenOfTheStructureNeitherRecognizesNorContradictsAThirdParty(): void {

		$sirenStructure = $this->getSiren();
		$name = 'Fournil des Sirènes '.uniqid();

		$eThirdPartyStructure = $this->createThirdPartyByName('Structure elle-même '.uniqid(), $sirenStructure);
		$eThirdParty = \thirdParty\ThirdPartyLib::getById($this->createThirdPartyByName($name, $this->getSiren())['id']);

		$eProof = $this->setRead($this->depositEmpty(), $sirenStructure);
		$eProof['thirdPartyName'] = $name;
		$eProof['vatNumber'] = ReadLib::getVatNumberBySiren($sirenStructure);

		foreach(self::getStructureNumbers($sirenStructure) as $case => [$siret, $vatNumber]) {

			$this->setStructureNumbers($siret, $vatNumber);

			$eStructure = \structure\Structure::getConnected();

			$this->assertEquals($eThirdParty['id'], MatchLib::getThirdParty($eProof, $eStructure)['id'] ?? NULL, $case.' : le nom lu reconnaît le tiers, le SIREN de la structure non');
			$this->assertFalse(MatchLib::isThirdPartyContradicted($eProof, $eThirdParty, $eStructure), $case.' : ni ne contredit le tiers des écritures');

		}

		$this->setStructureNumbers(NULL, NULL);

		$eStructure = \structure\Structure::getConnected();

		$this->assertEquals($eThirdPartyStructure['id'], MatchLib::getThirdParty($eProof, $eStructure)['id'] ?? NULL, 'ni SIRET ni numéro de TVA enregistré : le SIREN lu reconnaît le tiers qui le porte');
		$this->assertTrue(MatchLib::isThirdPartyContradicted($eProof, $eThirdParty, $eStructure), 'et contredit l\'autre');

	}

	public function testTheSirenOfTheStructureIsNotTheSeller(): void {

		$sirenStructure = $this->getSiren();
		$sirenSeller = $this->getSiren();

		$eThirdPartyStructure = $this->createThirdPartyByName('Structure elle-même '.uniqid(), $sirenStructure);
		$eThirdPartyOther = $this->createThirdPartyByName('Moulin sans facture '.uniqid());

		// Le vendeur des factures reçues du décor
		$eThirdPartySeller = \thirdParty\ThirdPartyLib::getById($this->getThirdParty()['id'], ['id', 'siren', 'siret']);
		$eThirdPartySeller['siren'] = $sirenSeller;
		\thirdParty\ThirdPartyLib::update($eThirdPartySeller, ['siren']); // Sans build() : il vérifierait la forme du SIREN, que `getSiren()` donne juste.

		foreach(self::getStructureNumbers($sirenStructure) as $case => [$siret, $vatNumber]) {

			$this->setStructureNumbers($siret, $vatNumber);

			$eInvoicing = $this->receiveInvoicing();
			$eProof = $this->readNumber($eInvoicing['number'], $sirenStructure, $eThirdPartySeller);

			$this->assertTrue($eProof['invoicing']->is($eInvoicing), $case.' : la facture du tiers de la pièce est trouvée, malgré le tiers au SIREN de la structure');

			// La pièce telle qu'elle est avant l'arrivée de sa facture, que la tâche compare ensuite
			Proof::model()->update($eProof, ['invoicing' => new \invoicing\Invoicing()]);
			$this->assertTrue($this->reload($eProof)['invoicing']->empty(), $case.' : contrôle du décor, la pièce n\'a plus de facture');

			MatchLib::treatByTask(new \queue\Task([
				'reference' => $this->eStructure['id'],
				'element' => $this->eStructure['id'],
				'tries' => 0,
			]));

			$this->assertTrue($this->reload($eProof)['invoicing']->is($eInvoicing), $case.' : par la tâche aussi');

			$eInvoicing = $this->receiveInvoicing();

			$this->assertTrue($this->readNumber($eInvoicing['number'], $sirenSeller, $eThirdPartyOther)['invoicing']->is($eInvoicing), $case.' : le SIREN d\'une autre entreprise désigne le vendeur avant le tiers de la pièce');

		}

		$this->setStructureNumbers(NULL, NULL);

		$eInvoicing = $this->receiveInvoicing();
		\invoicing\Invoicing::model()->update($eInvoicing, ['seller' => $eThirdPartyStructure]); // Sans build() : une facture reçue vient de la plateforme, pas d'un formulaire.

		$this->assertTrue($this->readNumber($eInvoicing['number'], $sirenStructure, $eThirdPartySeller)['invoicing']->is($eInvoicing), 'ni SIRET ni numéro de TVA enregistré : le tiers du SIREN lu est le vendeur, avant le tiers de la pièce');

	}

	public function testAThirdPartyChosenWithAnotherSirenKeepsTheSirenTyped(): void {

		$siren = $this->getSiren();
		$sirenOther = $this->getSiren();
		$eThirdPartyOther = $this->createThirdPartyByName('Moulin choisi '.uniqid(), $sirenOther);

		$this->assertTrue($siren !== $sirenOther, 'contrôle du décor : deux SIREN');

		$cThirdParty = $this->queryThirdParty('Moulin choisi');

		$this->assertTrue($cThirdParty->offsetExists($eThirdPartyOther['id']), 'le nom tapé dans le champ Tiers propose le tiers');
		$this->assertEquals($sirenOther, $cThirdParty[$eThirdPartyOther['id']]->getSiren(), 'avec son SIREN, que la ligne porte et que l\'écran ne pose que dans un champ SIREN vide ou identique');

		$eProof = $this->depositEmpty();

		$action = $this->runPage('doComplete', 'POST', [
			'id' => (string)$eProof['id'],
			'origin' => 'proof',
			'thirdParty' => (string)$eThirdPartyOther['id'],
			'siren' => $siren,
		], 'proof/proof');

		$this->assertTrue($action instanceof \ViewAction, 'le justificatif s\'enregistre');

		$eProof = $this->reload($eProof);

		$this->assertTrue($eProof['thirdParty']->is($eThirdPartyOther), 'avec le tiers choisi');
		$this->assertEquals($siren, $eProof['siren'], 'et le SIREN saisi, que le tiers ne remplace pas');

		$this->assertEquals($sirenOther, $this->prepareComplete($eProof)['thirdParty']->getSiren(), 'rouvert, l\'écran reçoit le SIREN du tiers pour le comparer au SIREN saisi');

	}

	public function testAProofWithoutThirdPartyLoadsNoThirdPartySiren(): void {

		$this->createThirdPartyByName('Fournil des Sirènes '.uniqid(), $this->getSiren());

		$this->assertTrue($this->prepareComplete($this->depositEmpty())['thirdParty']->empty(), 'sans tiers, l\'écran n\'en reçoit aucun, pas même le premier de la structure');

	}

	public function testTheRecordProposesTheThirdPartyOfTheSiren(): void {

		$siren = $this->getSiren();
		$eThirdParty = $this->createThirdPartyByName('Fournil des Sirènes '.uniqid(), $siren);

		$eProof = $this->depositEmpty();

		$action = $this->runPage('/@module/proof/Proof/doQuick', 'POST', [
			'id' => (string)$eProof['id'],
			'property' => 'siren',
			'siren' => $siren,
		], 'proof/proof');

		$this->assertTrue($action instanceof \ReloadLayerAction, 'le SIREN se saisit depuis la fiche');

		$eProof = $this->reload($eProof);

		$this->assertTrue($eProof['thirdParty']->empty(), 'la saisie rapide du SIREN ne pose pas de tiers');
		$this->assertEquals($eThirdParty['id'], ProofLib::getThirdPartyRetained($eProof)['id'], 'la fiche propose de retenir le seul tiers du SIREN');

		$this->createThirdPartyByName('Fournil des Sirènes bis '.uniqid(), siret: $siren.'00017');

		$this->assertTrue(ProofLib::getThirdPartyRetained($eProof)->empty(), 'deux tiers pour ce SIREN ne proposent rien');

	}

	/** Un justificatif lu, libre, sans tiers ni SIREN : « Corriger » en laisse saisir les deux. */
	private function depositEmpty(): Proof {

		$eProof = $this->depositOk();

		$eProof['reading'] = Proof::READ;
		$eProof['thirdParty'] = new \thirdParty\ThirdParty();
		$eProof['siren'] = NULL;

		// Posé sans `build()`, comme `ReadLib::write()` qui écrit ce que la lecture a relevé
		ProofLib::update($eProof, ['reading', 'thirdParty', 'siren']);

		$eProof = $this->reload($eProof);

		$this->assertTrue($eProof->acceptCorrectProperty('siren') and $eProof->acceptCorrectProperty('thirdParty'), 'contrôle du décor : le SIREN et le tiers se saisissent');

		return $eProof;

	}

	/** Une facture reçue du tiers du décor, sous le hash que son versement en comptabilité lui donnerait : deux factures n'ont jamais le même. */
	private function receiveInvoicing(): \invoicing\Invoicing {

		return $this->createInvoicingReceived(\journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE), 42.0);

	}

	/** Un justificatif lu à ce numéro et à ce SIREN, du tiers donné, tel que l'écriture l'a rapproché. */
	private function readNumber(string $number, string $siren, \thirdParty\ThirdParty $eThirdParty): Proof {

		$eProof = $this->depositEmpty();

		$eProof['number'] = $number;
		$eProof['siren'] = $siren;
		$eProof['thirdParty'] = $eThirdParty;

		// Posé sans `build()`, comme `ReadLib::write()` qui écrit ce que la lecture a relevé
		ProofLib::update($eProof, ['number', 'siren', 'thirdParty']);

		return $this->reload($eProof);

	}

	/** Le même justificatif, lu avec ce SIREN, tel que `MatchLib::getThirdParty()` le reçoit. */
	private function setRead(Proof $eProof, string $siren): Proof {

		$eProofRead = clone $this->reload($eProof);
		$eProofRead['siren'] = $siren;

		return $eProofRead;

	}

	/** Le justificatif tel que la page `complete` le prépare pour « Corriger le justificatif ». */
	private function prepareComplete(Proof $eProof): Proof {

		$action = $this->runPage('complete', 'GET', [
			'id' => (string)$eProof['id'],
			'origin' => 'proof',
		], 'proof/proof');

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception('écran refusé : '.get_class($action));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->e;

	}

	/** Les lignes que le champ SIREN reçoit pour ce texte tapé. */
	private function query(Proof $eProof, string $siren): array {

		$action = $this->runPage('querySiren', 'POST', [
			'id' => (string)$eProof['id'],
			'query' => $siren,
		], 'proof/proof');

		return $this->renderJson($action, 'proof/proof', 'querySiren');

	}

	/**
	 * Les tiers que le champ Tiers propose pour ce nom tapé. La vue de `thirdParty/index` ne se charge pas à
	 * côté de celle de `proof/proof`, les deux déclarant une vue `index` : la ligne se juge sur la donnée
	 * que la page lui prépare.
	 */
	private function queryThirdParty(string $name): \Collection {

		$action = $this->runPage('query', 'POST', [
			'query' => $name,
			'origin' => 'proof',
		], 'thirdParty/index');

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception('recherche refusée : '.get_class($action));
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->cThirdParty;

	}

	/** Les lignes que la vue JSON pousse au navigateur, sur ce que la page a préparé. Forme reprise de `BasketDue.t.php`. */
	private function renderJson(\Action $action, string $request, string $name): array {

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception('recherche refusée : '.get_class($action));
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		// Une vue s'enregistre sous son nom dans un registre unique du processus (`View::__construct()`), où deux fichiers
		// de vue qui déclarent `create` se refusent : le fichier se charge sur un registre vide, rendu ensuite tel quel.
		$views = new \ReflectionProperty(\View::class, 'views');
		$viewsBefore = $views->getValue();
		$views->setValue(NULL, []);

		try {

			require \Package::getFileFromUri($request, 'view');

			$view = \View::get($name, $action);
			$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
			$template->setData($data);

			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

			return $template->export()['results'];

		} finally {
			$views->setValue(NULL, $viewsBefore);
		}

	}

}
?>
