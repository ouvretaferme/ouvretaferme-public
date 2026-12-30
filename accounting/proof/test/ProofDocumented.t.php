<?php
namespace proof;

/**
 * Un justificatif dont une écriture porte la pièce se conserve (revue des justificatifs du 20/10) :
 * ni corbeille, ni suppression définitive, ni purge, ni retrait de sa dernière page, détaché compris.
 * La pièce se compare à `Proof::getDocument()`, par la collation de la colonne, sur les seules
 * écritures de l'exercice de la date du justificatif et du suivant, et sur les dettes de la clôture de
 * l'exercice précédent (décidé le 13/12), et sur toutes sans date ou pour une date qu'aucun exercice ne
 * contient.
 * Restaurer reste ouvert. Le justificatif sans numéro que le point des dettes cite par le nom de son fichier s'éprouve
 * dans `financialYear\ClosingAccrualProof`, qui en monte le décor. « Voir l'écriture » (R-53) se décide
 * sur le numéro et le tiers, dans les mêmes exercices et jusqu'à celui où la saisie s'écrirait, pour la fiche, la liste
 * et la correction par lot ; l'achat enregistré avant sa facture le dit aussi, et la fiche le montre. La saisie par lot s'éprouve dans
 * `WritingBatch`, la pièce en devise dans `WritingCurrency`.
 *
 * Lancement : dev/test package=proof file=ProofDocumented
 */
class ProofDocumentedTest extends ProofFixtureTest {

	// Les refus que le menu affiche ne se posent qu'à qui pourrait supprimer
	public function setUp(): void {

		parent::setUp();

		$this->connectAs(\structure\Role::FULL);

	}

	public function testACitedProofIsKept(): void {

		$eProof = $this->depositNumbered('FA-Q1-'.uniqid());
		$hash = $this->cite($eProof);

		$this->assertEquals([$eProof['number']], $this->getDocuments($hash), 'contrôle du décor : le rattachement a écrit le numéro en pièce, puis s\'est retiré');

		$eProof = $this->reload($eProof);

		$this->assertTrue($eProof['documented'], 'cité par une écriture');
		$this->assertFalse($eProof['attached'], 'contrôle du décor : détaché');
		$this->assertFalse($eProof->acceptDelete(), 'il ne va pas à la corbeille');
		$this->assertEquals('documented', $eProof->getDeleteRefusal(), 'et le menu dit pourquoi');

		$fw = new \FailWatch();

		ProofLib::delete($eProof);

		$this->assertTrue($fw->has('Proof::delete.documented'), 'la suppression relit la pièce sous verrou : '.$fw);
		$this->assertEquals(Proof::ACTIVE, $this->reload($eProof)['status'], 'et le justificatif reste');

		ProofLib::deleteIfFree($eProof);

		$this->assertEquals(Proof::ACTIVE, $this->reload($eProof)['status'], 'ni la suppression d\'un justificatif libre ne le prend');

		// La relecture sous verrou de `FileLib::delete()` ne s'éprouve pas ici
		$eFile = $this->getFile($eProof);
		$eFile['proof'] = $this->reload($eProof);

		$this->assertFalse($eFile->acceptDelete(), 'sa dernière page ne se retire pas');

	}

	/**
	 * Le rattachement passe après la pièce : détacher ne rouvrirait pas la suppression.
	 */
	public function testThePieceComesBeforeTheAttachment(): void {

		$eProof = $this->depositNumbered('FA-Q1-'.uniqid());
		$hash = $this->createOperationGroup(42.0, 'Écriture de ProofDocumented');

		$this->attachOperation($eProof, $hash);

		$eProof = $this->reload($eProof);

		$this->assertEquals([TRUE, TRUE], [$eProof['documented'], $eProof['attached']], 'contrôle du décor : rattaché et cité');
		$this->assertEquals('documented', $eProof->getDeleteRefusal(), 'la pièce passe en premier');

	}

	/**
	 * Une pièce saisie en minuscules désigne le même justificatif : la comparaison est celle de la base.
	 */
	public function testThePieceIsComparedByTheDatabase(): void {

		$number = 'FA-Q1-'.uniqid();

		$eProof = $this->depositNumbered($number);
		$hash = $this->createOperationGroup(42.0, 'Écriture de ProofDocumented');

		$this->setDocument($hash, strtolower($number).' ');

		$this->assertTrue($this->reload($eProof)['documented'], 'une autre casse et une espace finale désignent la même pièce');

		$eProofOther = $this->depositNumbered('FA-Q1-'.uniqid());

		$this->assertFalse($this->reload($eProofOther)['documented'], 'un autre numéro, aucune écriture');

	}

	public function testACitedProofInTheTrashIsKept(): void {

		$eProof = $this->depositNumbered('FA-Q1-'.uniqid());

		ProofLib::delete($eProof);

		$hash = $this->createOperationGroup(42.0, 'Écriture de ProofDocumented');
		$this->setDocument($hash, $eProof['number']);

		$eProofDeleted = $this->reload($eProof);
		ProofLib::fillPurgeDates(new \Collection([$eProofDeleted]));

		$this->assertEquals(Proof::DELETED, $eProofDeleted['status'], 'contrôle du décor : à la corbeille avant que l\'écriture le cite');
		$this->assertFalse($eProofDeleted->acceptPurge(), 'il ne se supprime pas définitivement');
		$this->assertEquals('documented', $eProofDeleted->getPurgeRefusal(), 'et le menu dit pourquoi');
		$this->assertEquals(NULL, $eProofDeleted['purgeDate'], 'aucune date de suppression définitive');

		$fw = new \FailWatch();

		ProofLib::purge($eProofDeleted, \securing\LogSetting::EVENT_PROOF_DELETE);

		$this->assertTrue($fw->has('Proof::purge.documented'), 'la purge relit la pièce sous verrou : '.$fw);

		$this->setClock(date('Y-m-d H:i:s', \Clock::shift('+ '.(ProofSetting::TRASH_DAYS + 1).' day')));

		ProofLib::purgeTrash();

		$this->assertEquals(Proof::DELETED, $this->reload($eProof)['status'], 'le vidage de la corbeille le laisse');

		ProofLib::restore($this->reload($eProof));

		$this->assertEquals(Proof::ACTIVE, $this->reload($eProof)['status'], 'il se restaure');

	}

	public function testAFreeProofGoesToTheTrash(): void {

		$eProof = $this->reload($this->depositNumbered('FA-Q1-'.uniqid()));

		$this->assertEquals([FALSE, TRUE, NULL], [$eProof['documented'], $eProof->acceptDelete(), $eProof->getDeleteRefusal()], 'libre, il va à la corbeille');

		ProofLib::delete($eProof);

		$eProofDeleted = $this->reload($eProof);

		$this->assertEquals([TRUE, NULL], [$eProofDeleted->acceptPurge(), $eProofDeleted->getPurgeRefusal()], 'et se supprime définitivement');

	}

	/**
	 * Un numéro qui porte « , » s'écrit en pièce sans elle, à la création des écritures comme au report
	 * du numéro sur les écritures rattachées, et reste reconnu.
	 */
	public function testANumberWithACommaIsKept(): void {

		$eProof = $this->depositNumbered('FA, Q1 '.uniqid());
		$document = str_replace(', ', ' ', $eProof['number']);

		$hash = $this->createOperationGroup(42.0, 'Écriture de ProofDocumented');

		$this->attachOperation($eProof, $hash);

		$this->assertEquals([$document], $this->getDocuments($hash), 'le report écrit le numéro sans sa virgule');
		$this->assertTrue($this->reload($eProof)['documented'], 'et le justificatif est reconnu');

		$eProof = $this->reload($eProof);

		$cOperation = WritingLib::getOperations($eProof, WritingLib::AMOUNT_MISMATCH, 42.0, \journal\Operation::DEBIT, 'Écriture de ProofDocumented', NULL, $this->getFinancialYear());

		$this->assertEquals([$document], array_values(array_unique($cOperation->getColumn('document'))), 'la création écrit la même pièce');

	}

	/**
	 * « Voir l'écriture » (R-53) demande le numéro et un tiers, quand la conservation se décide sans le
	 * tiers.
	 */
	public function testTheWrittenOperationAlsoMatchesTheThirdParty(): void {

		$eThirdParty = $this->createThirdParty('Fournil du décor '.uniqid());
		$eThirdPartyOther = $this->createThirdParty('Autre fournil du décor '.uniqid());

		$eProof = $this->depositNumbered('FA-R53-'.uniqid());
		$hash = $this->createOperationGroup(42.0, 'Écriture de ProofDocumented');

		$this->setDocument($hash, $eProof['number']);

		$this->assertTrue(WritingLib::getOperationByNumber($this->reload($eProof))->empty(), 'sans tiers des deux côtés, aucune : le numéro seul ne désigne pas l\'écriture du justificatif');
		$this->assertTrue($this->reload($eProof)['documented'], 'qui reste conservé, la pièce suffisant à la conservation');

		$this->setThirdParty($hash, $eThirdPartyOther);

		$this->assertTrue(WritingLib::getOperationByNumber($this->reload($eProof))->empty(), 'l\'écriture d\'un tiers, le justificatif sans tiers : aucune');

		$eProof['thirdParty'] = $eThirdParty;
		ProofLib::update($eProof, ['thirdParty']);

		$this->assertTrue(WritingLib::getOperationByNumber($this->reload($eProof))->empty(), 'un autre tiers : aucune');
		$this->assertTrue($this->reload($eProof)['documented'], 'alors que le justificatif reste conservé');

		$this->setThirdParty($hash, $eThirdParty);

		$this->assertEquals(min($this->getIds($hash)), WritingLib::getOperationByNumber($this->reload($eProof))['id'], 'le même tiers : l\'écriture');

		$eProofWithoutNumber = $this->reload($this->depositOk());

		$this->assertTrue(WritingLib::getOperationByNumber($eProofWithoutNumber)->empty(), 'sans numéro : aucune');

	}

	/**
	 * Le doublon mis à la corbeille, puis retenu par l'écriture créée depuis son jumeau, montre sur sa fiche
	 * les écritures qui le retiennent (`ProofLib::fillOperationsDocumented()`), et sa fiche existe pour
	 * cela (`ProofLib::hasReadLinks()`). Le jumeau, qui y est rattaché, ne les reprend pas : ses
	 * rattachements les portent déjà.
	 */
	public function testTheTrashedTwinShowsWhatKeepsIt(): void {

		$number = 'FA-Q1-'.uniqid();

		$eProof = $this->depositNumbered($number);
		$eProofTwin = $this->depositNumbered($number);
		$eProofFree = $this->depositNumbered('FA-Q1-'.uniqid());

		ProofLib::delete($eProofTwin);

		$hash = $this->createOperationGroup(42.0, 'Écriture de ProofDocumented');
		$this->attachOperation($eProof, $hash);

		$hashOther = $this->createOperationGroup(18.0, 'Autre écriture de ProofDocumented');
		$this->setDocument($hashOther, strtolower($number).' ');

		// Comme la fiche les lit (`$prepareLinks` de `proof.p.php`)
		$read = function(Proof $eProof): Proof {
			$eProof = $this->reload($eProof);
			WritingLib::fillWritable(new \Collection([$eProof]));
			ProofLib::fillOperationGroups($eProof);
			ProofLib::fillOperationsDocumented($eProof);
			return $eProof;
		};

		$eProofTwin = $read($eProofTwin);

		$this->assertEquals([Proof::DELETED, TRUE], [$eProofTwin['status'], $eProofTwin['documented']], 'contrôle du décor : le doublon est à la corbeille, retenu par la pièce');
		$this->assertEquals(0, $eProofTwin['linked'], 'contrôle du décor : sans rattachement à lui');
		$this->assertTrue(ProofLib::hasReadLinks($eProofTwin), 'à la corbeille, sa fiche porte la section qui montre les écritures');

		$hashes = $eProofTwin['cOperationDocumented']->getKeys();
		sort($hashes);
		$expected = [$hash, $hashOther];
		sort($expected);

		$this->assertEquals($expected, $hashes, 'le doublon montre les deux groupes qui portent sa pièce, l\'autre casse comprise');
		$this->assertEquals('Écriture de ProofDocumented', $eProofTwin['cOperationDocumented'][$hash]['description'], 'chaque groupe porte son résumé');
		$this->assertTrue($eProofTwin['cOperationDocumented'][$hash]['eFinancialYear']->notEmpty(), 'et son exercice, que le lien du livre journal demande');
		$this->assertEquals(count($this->getIds($hash)), $eProofTwin['cOperationDocumented'][$hash]['number'], 'et son nombre d\'écritures, que la colonne Comptabilité dit');

		$this->assertEquals([$hashOther], $read($eProof)['cOperationDocumented']->getKeys(), 'le jumeau ne reprend pas le groupe qui lui est rattaché');
		$this->assertTrue($read($eProofFree)['cOperationDocumented']->empty(), 'un justificatif libre n\'en montre aucun');

	}

	/**
	 * Les pièces se renumérotent d'un exercice à l'autre : la même pièce, écrite sur l'exercice qui précède
	 * celui de la date du justificatif, ne le montre ni ne le retient. Écrite sur le même exercice ou sur le
	 * suivant, où le produit écrit la pièce d'un exercice clos, elle le montre et le retient. Sur l'exercice
	 * précédent, seule la dette de sa clôture compte, qui cite une facture reçue après (hash en
	 * `HASH_LETTER_ACCRUAL`), pas une autre écriture de son dernier jour. Sans date, ou pour une date
	 * qu'aucun exercice ne contient, toutes les écritures comptent.
	 */
	public function testOnlyTheFinancialYearOfTheDateCounts(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearBefore = \financialYear\FinancialYearLib::getAll()
			->find(fn(\financialYear\FinancialYear $e) => $e['endDate'] < $eFinancialYear['startDate'])
			->first() ?? new \financialYear\FinancialYear();

		if($this->assertDecorPresent($eFinancialYearBefore->notEmpty(), 'un exercice avant l\'exercice ouvert de la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$number = 'A90-'.uniqid();

		$eProof = $this->depositNumbered($number);
		$this->setDate($eProof, $eFinancialYear['startDate']);

		$hashBefore = $this->createOperationGroup(23.90, 'Écriture de l\'exercice précédent', $eFinancialYearBefore['endDate']);
		$this->setDocument($hashBefore, $number);
		$this->setFinancialYear($hashBefore, $eFinancialYearBefore);

		$read = function(Proof $eProof): Proof {
			$eProof = $this->reload($eProof);
			WritingLib::fillWritable(new \Collection([$eProof]));
			ProofLib::fillOperationGroups($eProof);
			ProofLib::fillOperationsDocumented($eProof);
			return $eProof;
		};

		$eProofRead = $read($eProof);

		$this->assertFalse($eProofRead['documented'], 'la pièce de l\'exercice précédent ne retient pas le justificatif');
		$this->assertTrue($eProofRead->acceptDelete(), 'qui va à la corbeille');
		$this->assertTrue($eProofRead['cOperationDocumented']->empty(), 'et dont la fiche ne la montre pas');

		$numberNext = 'FA-NEXT-'.uniqid();

		$eProofNext = $this->depositNumbered($numberNext);
		$this->setDate($eProofNext, $eFinancialYearBefore['endDate']);

		$this->assertEquals([$eFinancialYearBefore['id'], $eFinancialYear['id']], ProofLib::getDocumentFinancialYears($this->reload($eProofNext))->getIds(), 'contrôle du décor : l\'exercice ouvert suit celui de la date');

		$hashNext = $this->createOperationGroup(23.90, 'Écriture de l\'exercice suivant');
		$this->setDocument($hashNext, $numberNext);

		$eProofRead = $read($eProofNext);

		$this->assertTrue($eProofRead['documented'], 'la pièce de l\'exercice suivant retient le justificatif');
		$this->assertEquals('documented', $eProofRead->getDeleteRefusal(), 'qui ne va pas à la corbeille');
		$this->assertEquals([$hashNext], $eProofRead['cOperationDocumented']->getKeys(), 'et dont la fiche la montre');

		// Une facture reçue le 10 janvier pour un service de l'exercice précédent, écrite en dette à sa clôture
		// sous son numéro, et son justificatif au même numéro, non rattaché
		$numberAccrual = 'FA-FNP-'.uniqid();

		$eProofAccrual = $this->depositNumbered($numberAccrual);
		$this->setDate($eProofAccrual, date('Y-m-d', strtotime($eFinancialYear['startDate'].' + 9 day')));

		$hashOrdinary = $this->createOperationGroup(23.90, 'Écriture ordinaire du dernier jour', $eFinancialYearBefore['endDate']);
		$this->setDocument($hashOrdinary, $numberAccrual);
		$this->setFinancialYear($hashOrdinary, $eFinancialYearBefore);

		$this->assertFalse($read($eProofAccrual)['documented'], 'une écriture ordinaire du dernier jour de l\'exercice précédent ne le retient pas');

		$hashAccrual = $this->createOperationGroup(23.90, 'Facture non parvenue', $eFinancialYearBefore['endDate'], letter: \journal\JournalSetting::HASH_LETTER_ACCRUAL);
		$this->setDocument($hashAccrual, $numberAccrual);
		$this->setFinancialYear($hashAccrual, $eFinancialYearBefore);

		$eProofRead = $read($eProofAccrual);

		$this->assertTrue($eProofRead['documented'], 'la dette de la clôture précédente le retient');
		$this->assertEquals('documented', $eProofRead->getDeleteRefusal(), 'il ne va pas à la corbeille');
		$this->assertEquals([$hashAccrual], $eProofRead['cOperationDocumented']->getKeys(), 'et sa fiche montre la dette, sans l\'écriture ordinaire');

		$eProofUndated = $this->depositNumbered($number);
		$eProofOutside = $this->depositNumbered($number);
		$this->setDate($eProofOutside, '1990-06-15');

		// Les trois dans la même lecture, chacun sous sa borne
		$cProof = new \Collection([
			$eProof['id'] => ProofLib::getById($eProof['id']),
			$eProofUndated['id'] => ProofLib::getById($eProofUndated['id']),
			$eProofOutside['id'] => ProofLib::getById($eProofOutside['id']),
		]);
		ProofLib::fillDocumented($cProof);

		$this->assertEquals([FALSE, TRUE, TRUE], $cProof->getColumn('documented'), 'daté de l\'exercice ouvert, non retenu ; sans date, retenu ; daté hors de tout exercice, retenu');
		$this->assertEquals([$hashBefore], $read($eProofUndated)['cOperationDocumented']->getKeys(), 'sans date, la fiche montre l\'écriture de l\'exercice précédent');

		$hash = $this->createOperationGroup(23.90, 'Écriture du même exercice');
		$this->setDocument($hash, strtolower($number));

		$eProofRead = $read($eProof);

		$this->assertTrue($eProofRead['documented'], 'la pièce du même exercice le retient');
		$this->assertEquals('documented', $eProofRead->getDeleteRefusal(), 'il ne va plus à la corbeille');
		$this->assertEquals([$hash], $eProofRead['cOperationDocumented']->getKeys(), 'et sa fiche ne montre que l\'écriture du même exercice');

	}

	/**
	 * Un fournisseur reprend ses numéros chaque année : l'écriture de même numéro et de même tiers d'un exercice
	 * antérieur ne dit pas le justificatif déjà écrit, ni sur sa fiche, ni dans la liste, ni à la correction par
	 * lot. Celle de son exercice ou du suivant le dit, comme la dette de la clôture précédente, et toutes le
	 * disent sans date, ou pour une date qu'aucun exercice ne contient. Au livre des recettes, la liste ne
	 * propose aucune saisie, la fiche et la correction par lot suivent la même règle.
	 */
	public function testTheWrittenOperationIsOfTheFinancialYearOfTheDate(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearBefore = $this->getFinancialYearBefore();

		if($this->assertDecorPresent($eFinancialYearBefore->notEmpty(), 'un exercice avant l\'exercice ouvert de la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear, $eFinancialYearBefore) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isWritable = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);

			$eThirdParty = $this->createThirdPartyByName('Fournisseur qui renumérote '.uniqid());
			$number = 'É-'.uniqid();

			$hashBefore = $this->createOperationGroup(120.0, 'Achat de l\'exercice précédent', $eFinancialYearBefore['startDate'], eThirdParty: $eThirdParty);
			$this->setDocument($hashBefore, $number);
			$this->setFinancialYear($hashBefore, $eFinancialYearBefore);
			$idBefore = min($this->getIds($hashBefore));

			$eProof = $this->depositPurchase($number, $eThirdParty, $eFinancialYear['startDate']);
			$eProofBefore = $this->depositPurchase($number, $eThirdParty, $eFinancialYearBefore['startDate']);
			$eProofUndated = $this->depositPurchase($number, $eThirdParty, NULL);
			$eProofOutside = $this->depositPurchase($number, $eThirdParty, '1990-06-15');

			$eProofOther = $this->depositPurchase($number, $this->createThirdPartyByName('Autre fournisseur au même numéro '.uniqid()), $eFinancialYear['startDate']);

			$proofs = [$eProof, $eProofBefore, $eProofUndated, $eProofOutside, $eProofOther];

			$this->assertWritten([NULL, $idBefore, $idBefore, $idBefore, NULL], $proofs, $isWritable, $regime.', écrite dans l\'exercice précédent');

			$hash = $this->createOperationGroup(120.0, 'Achat de l\'exercice', eThirdParty: $eThirdParty);
			$this->setDocument($hash, mb_strtolower($number).' ');

			$this->assertWritten([min($this->getIds($hash)), $idBefore, $idBefore, $idBefore, NULL], $proofs, $isWritable, $regime.', écrite dans chacun des deux exercices');

			// Une pièce d'un exercice clos s'écrit dans l'exercice du jour
			$numberNext = 'FA-NEXT-'.uniqid();
			$eProofNext = $this->depositPurchase($numberNext, $eThirdParty, $eFinancialYearBefore['endDate']);

			$this->assertWritten([NULL], [$eProofNext], $isWritable, $regime.', d\'un exercice clos, sans écriture');

			$hashNext = $this->createOperationGroup(120.0, 'Achat de l\'exercice clos', eThirdParty: $eThirdParty);
			$this->setDocument($hashNext, $numberNext);

			$this->assertWritten([min($this->getIds($hashNext))], [$eProofNext], $isWritable, $regime.', d\'un exercice clos, écrite dans le suivant');

			$numberAccrual = 'FA-FNP-'.uniqid();
			$eProofAccrual = $this->depositPurchase($numberAccrual, $eThirdParty, $eFinancialYear['startDate']);

			$hashAccrual = $this->createOperationGroup(120.0, 'Facture non parvenue', $eFinancialYearBefore['endDate'], eThirdParty: $eThirdParty, letter: \journal\JournalSetting::HASH_LETTER_ACCRUAL);
			$this->setDocument($hashAccrual, $numberAccrual);
			$this->setFinancialYear($hashAccrual, $eFinancialYearBefore);

			$this->assertWritten([min($this->getIds($hashAccrual))], [$eProofAccrual], $isWritable, $regime.', dette de la clôture précédente');

		});

	}

	/**
	 * L'achat enregistré avant sa facture, dans l'exercice précédent, dit la facture déjà écrite : la charge ou
	 * l'immobilisation du même numéro et du même tiers, au plus deux mois avant la date de la pièce, quels qu'en soient
	 * le montant, le sens et le règlement. Un acompte et une date plus ancienne laissent la pièce à écrire. La fiche
	 * montre toutes les écritures en cause, dont aucune ne retient le justificatif, comme avant.
	 */
	public function testAPurchaseWrittenBeforeItsInvoiceIsWritten(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearBefore = $this->getFinancialYearBefore();

		if($this->assertDecorPresent($eFinancialYearBefore->notEmpty(), 'un exercice avant l\'exercice ouvert de la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$date = date('Y-m-d', strtotime($eFinancialYear['startDate'].' + 4 days'));
		$datePaid = $eFinancialYearBefore['endDate'];
		$dateLimit = date('Y-m-d', strtotime($date.' - 2 months'));
		$dateTooOld = date('Y-m-d', strtotime($dateLimit.' - 1 day'));

		$this->assertTrue($dateLimit < $eFinancialYear['startDate'], 'contrôle du décor : les deux mois commencent dans l\'exercice précédent');

		$debit = \journal\Operation::DEBIT;
		$credit = \journal\Operation::CREDIT;

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYearBefore, $date, $datePaid, $dateLimit, $dateTooOld, $debit, $credit) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$eThirdParty = $this->createThirdPartyByName('Fournisseur enregistré d\'avance '.uniqid());
			$eThirdPartyEmployee = $this->createThirdPartyByName('Salarié qui avance '.uniqid());

			// La charge d'un achat, et sa TVA chez une structure assujettie
			$getCharge = fn(float $amount, string $type = \journal\Operation::DEBIT) => $hasVat ?
				[['606', $type, round($amount / 1.2, 2)], ['44566', $type, round($amount / 6, 2)]] :
				[['606', $type, $amount]];

			// Le montant de la pièce, les groupes d'écritures par date, et s'ils disent la pièce écrite. Une ligne porte le
			// numéro et le tiers de la pièce, sauf ceux qu'elle donne
			$cases = [
				'banque' => [120.0, [[$datePaid, [...$getCharge(120), ['512', $credit, 120]]]], TRUE],
				'caisse' => [120.0, [[$datePaid, [...$getCharge(120), ['531', $credit, 120]]]], TRUE],
				'facture au 401' => [120.0, [[$datePaid, [...$getCharge(120), ['401', $credit, 120]]]], TRUE],
				'avancée par un associé au 455' => [120.0, [[$datePaid, [...$getCharge(120), ['455', $credit, 120, NULL, new \thirdParty\ThirdParty()]]]], TRUE],
				'avancée par un salarié au 421' => [120.0, [[$datePaid, [...$getCharge(120), ['421', $credit, 120, NULL, $eThirdPartyEmployee]]]], TRUE],
				'deux factures dans un paiement' => [120.0, [[$datePaid, [...$getCharge(120), ['606', $debit, 60, 'FA-JOINTE-'.uniqid()], ['512', $credit, 180]]]], TRUE],
				'règlement en deux fois' => [120.0, [[$dateLimit, [...$getCharge(60), ['512', $credit, 60]]], [$datePaid, [...$getCharge(60), ['512', $credit, 60]]]], TRUE],
				'frais bancaires dans le groupe' => [120.0, [[$datePaid, [...$getCharge(120), ['627', $debit, 2, NULL, new \thirdParty\ThirdParty()], ['512', $credit, 122]]]], TRUE],
				'frais bancaires au tiers de la pièce' => [120.0, [[$datePaid, [...$getCharge(120), ['627', $debit, 2], ['512', $credit, 122]]]], TRUE],
				'autoliquidation' => [120.0, [[$datePaid, [['606', $debit, 120], ['44566', $debit, 24], ['4452', $credit, 24], ['512', $credit, 120]]]], TRUE],
				'TVA à moitié déductible' => [120.0, [[$datePaid, [['606', $debit, 110], ['44566', $debit, 10], ['512', $credit, 120]]]], TRUE],
				'emballages consignés' => [120.0, [[$datePaid, [['606', $debit, 100], ['4096', $debit, 20], ['512', $credit, 120]]]], TRUE],
				'escompte obtenu' => [120.0, [[$datePaid, [...$getCharge(120), ['765', $credit, 2], ['512', $credit, 118]]]], TRUE],
				'acompte déduit' => [120.0, [[$datePaid, [...$getCharge(120), ['4091', $credit, 40], ['512', $credit, 80]]]], TRUE],
				'part privée au 455' => [120.0, [[$datePaid, [['606', $debit, 60], ['455', $debit, 60], ['512', $credit, 120]]]], TRUE],
				'immobilisation' => [120.0, [[$datePaid, [['2154', $debit, 120], ['512', $credit, 120]]]], TRUE],
				'avoir au 401' => [-120.0, [[$datePaid, [...$getCharge(120, $credit), ['401', $debit, 120]]]], TRUE],
				'avoir remboursé' => [-120.0, [[$datePaid, [...$getCharge(120, $credit), ['512', $debit, 120]]]], TRUE],
				'avoir déduit du paiement d\'une facture' => [-20.0, [[$datePaid, [['606', $debit, 120, 'FA-PAYEE-'.uniqid()], ...$getCharge(20, $credit), ['512', $credit, 100]]]], TRUE],
				'autre montant' => [120.0, [[$datePaid, [...$getCharge(80), ['401', $credit, 80]]]], TRUE],
				'achat au numéro d\'un avoir' => [-120.0, [[$datePaid, [...$getCharge(120), ['401', $credit, 120]]]], TRUE],
				'deux mois avant, jour pour jour' => [120.0, [[$dateLimit, [...$getCharge(120), ['512', $credit, 120]]]], TRUE],
				'plus de deux mois avant' => [120.0, [[$dateTooOld, [...$getCharge(120), ['512', $credit, 120]]]], FALSE],
				'acompte' => [120.0, [[$datePaid, [['4091', $debit, 120], ['512', $credit, 120]]]], FALSE],
				'acompte et sa TVA' => [120.0, [[$datePaid, [['4091', $debit, 100], ['44566', $debit, 20], ['512', $credit, 120]]]], FALSE],
			];

			$proofs = [];
			$expected = [];
			$hashes = [];

			foreach($cases as $case => [$amount, $groups, $isWritten]) {

				$number = 'FA-AVANCE-'.uniqid();
				$ids = [];
				$hashes[$case] = [];

				foreach($groups as [$dateOperation, $lines]) {

					$hash = $this->createWrittenGroup($eFinancialYearBefore, $dateOperation, $lines, $number, $eThirdParty);

					if($isWritten) {
						$ids = array_merge($ids, \journal\Operation::model()
							->select('id')
							->whereHash($hash)
							->whereDocument($number)
							->whereThirdParty($eThirdParty)
							->where('m1.accountLabel LIKE "6%" OR m1.accountLabel LIKE "2%"')
							->getColumn('id'));
						$hashes[$case][] = $hash;
					}

				}

				$proofs[$case] = $this->depositPurchase($number, $eThirdParty, $date, $amount);
				$expected[] = $isWritten ? min($ids) : NULL;

			}

			$isWritable = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);

			$this->assertWritten($expected, array_values($proofs), $isWritable, $regime.', '.implode(' / ', array_keys($cases)));
			$this->assertNotDocumented(array_values($proofs), $regime);
			$this->assertShown($hashes, $proofs, $isWritable, $regime);

		});

	}

	/**
	 * Une pièce d'un exercice clos depuis longtemps, écrite à la main dans l'exercice du jour, où sa saisie s'écrirait :
	 * elle est déjà écrite. L'écriture du même numéro dans un exercice ouvert d'avance ne le dit pas. Aucune ne retient
	 * le justificatif, comme avant, et la fiche montre celle qui le dit écrit.
	 */
	public function testAPurchaseOfAnOldFinancialYearIsWrittenInTheCurrentOne(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$years = $this->getFinancialYearsAround();

		if($years === NULL) {
			return;
		}

		['old' => $eFinancialYearOld, 'next' => $eFinancialYearNext] = $years;

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear, $eFinancialYearOld, $eFinancialYearNext) {

			$this->setRegime($accountingMode, $hasVat);

			$this->assertWrittenByFinancialYear($eFinancialYearOld, [
				'écrite dans l\'exercice du jour' => [$eFinancialYear, TRUE],
				'écrite dans un exercice ouvert d\'avance' => [$eFinancialYearNext, FALSE],
			], $accountingMode, $hasVat);

		});

	}

	/**
	 * Le 1er janvier passé, la pièce d'un exercice clos écrite l'année d'avant reste écrite : l'exercice de cette écriture
	 * n'est plus celui du jour ni aucun de ceux que lit la conservation.
	 */
	public function testAPurchaseOfAnOldFinancialYearStaysWrittenTheYearAfter(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eFinancialYear = $this->getFinancialYear();
		$years = $this->getFinancialYearsAround();

		if($years === NULL) {
			return;
		}

		['old' => $eFinancialYearOld, 'next' => $eFinancialYearNext] = $years;

		if($this->assertDecorPresent($eFinancialYearNext['status'] === \financialYear\FinancialYear::OPEN, 'l\'exercice qui suit l\'exercice ouvert de la structure '.static::STRUCTURE.' est ouvert') === FALSE) {
			return;
		}

		$this->setClock(date('Y-m-d', strtotime($eFinancialYearNext['startDate'].' + 9 days')).' 10:00:00');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear, $eFinancialYearOld, $eFinancialYearNext) {

			$this->setRegime($accountingMode, $hasVat);

			// Sans FinancialYearLib : le cas ne lit que la tenue de l'exercice où la pièce s'écrirait
			\financialYear\FinancialYear::model()->update($eFinancialYearNext, ['accountingMode' => $accountingMode]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertWrittenByFinancialYear($eFinancialYearOld, [
				'l\'année d\'après, dans l\'exercice précédent' => [$eFinancialYear, TRUE],
				'l\'année d\'après, dans l\'exercice du jour' => [$eFinancialYearNext, TRUE],
			], $accountingMode, $hasVat);

		});

	}

	/** Une pièce du dernier jour de `$eFinancialYearProof`, écrite dans chacun des exercices donnés. */
	private function assertWrittenByFinancialYear(\financialYear\FinancialYear $eFinancialYearProof, array $cases, string $accountingMode, bool $hasVat): void {

		$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
		$isWritable = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING);

		$eThirdParty = $this->createThirdPartyByName('Fournisseur d\'un exercice clos '.uniqid());
		$proofs = [];
		$expected = [];
		$hashes = [];

		foreach($cases as $case => [$eFinancialYearOperation, $isWritten]) {

			$number = 'FA-CLOS-'.uniqid();

			$hash = $this->createOperationGroup(120.0, 'Achat d\'un exercice clos', $eFinancialYearOperation['startDate'], eThirdParty: $eThirdParty);
			$this->setDocument($hash, $number);
			$this->setFinancialYear($hash, $eFinancialYearOperation);

			$proofs[$case] = $this->depositPurchase($number, $eThirdParty, $eFinancialYearProof['endDate']);
			$expected[] = $isWritten ? min($this->getIds($hash)) : NULL;
			$hashes[$case] = $isWritten ? [$hash] : [];

		}

		$this->assertWritten($expected, array_values($proofs), $isWritable, $regime.', '.implode(' / ', array_keys($cases)));
		$this->assertNotDocumented(array_values($proofs), $regime);
		$this->assertShown($hashes, $proofs, $isWritable, $regime);

	}

	/**
	 * L'exercice clos deux exercices avant l'exercice ouvert, et celui qui suit l'exercice ouvert.
	 *
	 * @return ?array{old: \financialYear\FinancialYear, next: \financialYear\FinancialYear}
	 */
	private function getFinancialYearsAround(): ?array {

		$getNext = fn(int $order, string $startDate) => \financialYear\FinancialYearLib::getAll()
			->find(fn(\financialYear\FinancialYear $e) => ($e['startDate'] <=> $startDate) === $order)
			->sort(['startDate' => ($order === 1) ? SORT_ASC : SORT_DESC])
			->first() ?? new \financialYear\FinancialYear();

		$eFinancialYearBefore = $this->getFinancialYearBefore();
		$eFinancialYearOld = $eFinancialYearBefore->empty() ? $eFinancialYearBefore : $getNext(-1, $eFinancialYearBefore['startDate']);
		$eFinancialYearNext = $getNext(1, $this->getFinancialYear()['startDate']);

		if(
			$this->assertDecorPresent($eFinancialYearOld->notEmpty() and $eFinancialYearOld['status'] === \financialYear\FinancialYear::CLOSE, 'un exercice clos deux exercices avant l\'exercice ouvert de la structure '.static::STRUCTURE) === FALSE or
			$this->assertDecorPresent($eFinancialYearNext->notEmpty(), 'un exercice après l\'exercice ouvert de la structure '.static::STRUCTURE) === FALSE
		) {
			return NULL;
		}

		return ['old' => $eFinancialYearOld, 'next' => $eFinancialYearNext];

	}

	/**
	 * Un groupe d'écritures sous le numéro et le tiers d'une pièce, ligne à ligne : le compte, le sens, le montant, et le
	 * numéro ou le tiers d'une ligne qui a les siens.
	 */
	private function createWrittenGroup(\financialYear\FinancialYear $eFinancialYear, string $date, array $lines, string $number, \thirdParty\ThirdParty $eThirdParty): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach($lines as $line) {

			[$class, $type, $amount] = $line;

			// Sans OperationLib, comme createOperationGroup()
			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'journalCode' => $this->getJournalCode(-$amount),
				'hash' => $hash,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'thirdParty' => $line[4] ?? $eThirdParty,
				'document' => $line[3] ?? $number,
				'date' => $date,
				'occurredAt' => $date,
				'description' => 'Achat enregistré avant sa facture',
				'amount' => $amount,
				'type' => $type,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

		return $hash;

	}

	/** Les groupes d'écritures que montre la fiche de chaque justificatif : ceux qui le disent déjà écrit. */
	private function assertShown(array $expected, array $proofs, bool $isWritable, string $regime): void {

		foreach($proofs as $case => $eProof) {

			$eProof = $this->reload($eProof);

			WritingLib::fillWritable(new \Collection([$eProof]));
			ProofLib::fillOperationGroups($eProof);
			ProofLib::fillOperationsDocumented($eProof);

			$hashes = $eProof['cOperationDocumented']->getKeys();
			sort($hashes);
			sort($expected[$case]);

			// Au livre des recettes, « Créer les écritures comptables » n'est jamais proposé : rien à expliquer
			$this->assertEquals(($isWritable or $eProof['documented']) ? $expected[$case] : [], $hashes, $regime.', '.$case.' : la fiche montre les écritures qui la disent écrite');

		}

	}

	private function assertNotDocumented(array $proofs, string $regime): void {

		$cProof = new \Collection(array_map($this->reload(...), $proofs));

		ProofLib::fillDocumented($cProof);

		$this->assertEquals(array_fill(0, count($proofs), FALSE), array_values($cProof->getColumn('documented')), $regime.' : aucune ne retient le justificatif');

	}

	/**
	 * Une structure qui n'a encore ouvert aucun exercice : rien ne borne la recherche, l'écriture de même numéro
	 * et de même tiers dit le justificatif déjà écrit, et la liste se lit.
	 */
	public function testTheWrittenOperationWithoutFinancialYear(): void {

		$eThirdParty = $this->createThirdPartyByName('Fournisseur sans exercice '.uniqid());
		$number = 'FA-SANS-'.uniqid();

		$eProof = $this->depositPurchase($number, $eThirdParty, $this->getFinancialYear()['startDate']);
		$hash = $this->createOperationGroup(120.0, 'Achat du décor', eThirdParty: $eThirdParty);
		$this->setDocument($hash, $number);

		// Sans FinancialYearLib::delete(), qui ne retire qu'un exercice sans écriture
		\financialYear\FinancialYear::model()
			->whereId('>', 0)
			->delete();

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue(\financialYear\FinancialYearLib::getAll()->empty(), 'contrôle du décor : aucun exercice');
		$this->assertEquals(min($this->getIds($hash)), WritingLib::getOperationByNumber($this->reload($eProof))['id'], 'l\'écriture du même numéro et du même tiers');

	}

	/**
	 * L'écriture qui dit chaque justificatif déjà écrit, ou NULL, la même pour la fiche, pour la liste, lue d'un
	 * coup, et pour la correction par lot, qui écarte alors le justificatif.
	 */
	private function assertWritten(array $expected, array $proofs, bool $isWritable, string $case): void {

		$cProof = new \Collection();

		foreach($proofs as $eProof) {
			$cProof[$eProof['id']] = $this->reload($eProof);
		}

		$this->assertEquals($expected, array_values($cProof->makeArray(fn(Proof $eProof) => WritingLib::getOperationByNumber($eProof)['id'] ?? NULL)), $case.' : la fiche');

		WritingLib::fillWritable($cProof);

		$this->assertEquals(array_fill(0, count($proofs), $isWritable), $cProof->getColumn('isWritable'), $case.', contrôle du décor : la saisie se propose à l\'engagement seulement');
		$this->assertEquals(
			$isWritable ? $expected : array_fill(0, count($proofs), NULL),
			array_values($cProof->makeArray(fn(Proof $eProof) => $eProof['eOperationDocumented']['id'] ?? NULL)),
			$case.' : la liste'
		);

		$checked = CorrectBatchLib::check($this->getStructureFull(), CorrectBatchLib::getByIds($cProof->getIds()), 'nature', Proof::RECEIPT);

		$this->assertEquals(
			array_map(fn(?int $id) => ($id === NULL) ? NULL : CorrectBatchLib::WRITTEN, $expected),
			array_map(fn(int $id) => $checked['ignored'][$id]['reason'] ?? NULL, $cProof->getIds()),
			$case.' : la correction par lot'
		);

	}

	/** Une facture d'achat telle que la lecture la laisse. */
	private function depositPurchase(string $number, \thirdParty\ThirdParty $eThirdParty, ?string $date, float $amount = 120.0): Proof {

		$eProof = $this->depositOk();
		$eProof['reading'] = Proof::READ;
		$eProof['nature'] = ($amount < 0) ? Proof::CREDIT_NOTE : Proof::INVOICE;
		$eProof['direction'] = Proof::IN;
		$eProof['number'] = $number;
		$eProof['thirdParty'] = $eThirdParty;
		$eProof['date'] = $date;
		$eProof['amount'] = $amount;
		$eProof['vatByRate'] = [['rate' => 20, 'base' => round($amount / 1.2, 2), 'amount' => round($amount / 6, 2)]];
		$eProof['currency'] = 'EUR';

		ProofLib::update($eProof, ['reading', 'nature', 'direction', 'number', 'thirdParty', 'date', 'amount', 'vatByRate', 'currency']);

		return $eProof;

	}

	private function getFinancialYearBefore(): \financialYear\FinancialYear {

		return \financialYear\FinancialYearLib::getAll()
			->find(fn(\financialYear\FinancialYear $e) => $e['endDate'] < $this->getFinancialYear()['startDate'])
			->sort(['startDate' => SORT_DESC])
			->first() ?? new \financialYear\FinancialYear();

	}

	/**
	 * Le doublon d'un jumeau actif qui porte la même pièce n'est plus retenu par elle (décidé le 13/12) : le
	 * jumeau, retenu, la conserve, et le doublon va à la corbeille. Le régime ne change ni la pièce écrite ni la
	 * règle, les quatre le prouvent.
	 */
	public function testADuplicateOfACitedTwinGoesToTheTrash(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			[$eProofTwin, $eProofDuplicate] = $this->depositTwins();

			$hash = $this->createOperationGroup(92.36, 'Écriture du jumeau');
			$this->attachOperation($eProofTwin, $hash);

			$this->assertEquals([$eProofTwin['number']], $this->getDocuments($hash), $regime.', contrôle du décor : le rattachement du jumeau a écrit sa pièce');

			$eProofTwin = $this->reload($eProofTwin);
			$eProofDuplicate = $this->reload($eProofDuplicate);

			$this->assertTrue($eProofTwin['documented'], $regime.' : le jumeau rattaché reste retenu par la pièce');
			$this->assertFalse($eProofDuplicate['documented'], $regime.' : le doublon ne l\'est plus, le jumeau conserve la pièce');
			$this->assertEquals([TRUE, NULL], [$eProofDuplicate->acceptDelete(), $eProofDuplicate->getDeleteRefusal()], $regime.' : le doublon va à la corbeille');

			$fw = new \FailWatch();

			ProofLib::delete($eProofDuplicate);

			$this->assertTrue($fw->ok(), $regime.' : la relecture sous verrou l\'accepte : '.$fw);
			$this->assertEquals(Proof::DELETED, $this->reload($eProofDuplicate)['status'], $regime.' : le doublon est à la corbeille');

			$eProofDeleted = $this->reload($eProofDuplicate);

			$this->assertEquals([TRUE, 'documented'], [$eProofDeleted['documented'], $eProofDeleted->getPurgeRefusal()], $regime.' : à la corbeille, sans jumeau, la pièce le retient de nouveau et il ne se purge pas');
			$this->assertEquals([Proof::ACTIVE, TRUE], [$this->reload($eProofTwin)['status'], $this->reload($eProofTwin)['documented']], $regime.' : le jumeau reste, retenu');

		});

	}

	/**
	 * Sans jumeau actif, le doublon retrouve la pièce : le jumeau à la corbeille avant l'écriture ne la conserve
	 * plus. Restauré, il redevient le jumeau qui la conserve.
	 */
	public function testADuplicateIsKeptWithoutItsTwin(): void {

		[$eProofTwin, $eProofDuplicate] = $this->depositTwins();

		ProofLib::delete($eProofTwin);

		$hash = $this->createOperationGroup(92.36, 'Écriture du doublon');
		$this->setDocument($hash, $eProofDuplicate['number']);

		$eProofDuplicate = $this->reload($eProofDuplicate);

		$this->assertTrue($eProofDuplicate['duplicateOf']->empty(), 'contrôle du décor : le jumeau à la corbeille n\'est plus celui du doublon');
		$this->assertTrue($eProofDuplicate['documented'], 'le doublon est retenu par la pièce');
		$this->assertEquals('documented', $eProofDuplicate->getDeleteRefusal(), 'il ne va pas à la corbeille');

		$fw = new \FailWatch();

		ProofLib::delete($eProofDuplicate);

		$this->assertTrue($fw->has('Proof::delete.documented'), 'la relecture sous verrou le refuse : '.$fw);

		ProofLib::restore($this->reload($eProofTwin));

		$eProofDuplicate = $this->reload($eProofDuplicate);

		$this->assertTrue($eProofDuplicate['duplicateOf']->is($eProofTwin), 'contrôle du décor : restauré, le jumeau redevient celui du doublon');
		$this->assertEquals([TRUE, FALSE], [$this->reload($eProofTwin)['documented'], $eProofDuplicate['documented']], 'le jumeau conserve la pièce, le doublon est libre');

	}

	/** Deux dépôts du même vendeur au même numéro : le second est le doublon du premier (`MatchLib::match()`). */
	private function depositTwins(): array {

		$eThirdParty = $this->createThirdPartyByName('Fournisseur du doublon '.uniqid());
		$number = 'FA-DBL-'.uniqid();

		$cProof = new \Collection();

		foreach([0, 1] as $position) {

			$eProof = $this->depositOk();
			$eProof['number'] = $number;
			$eProof['thirdParty'] = $eThirdParty;

			ProofLib::update($eProof, ['number', 'thirdParty']);

			$cProof[$position] = $this->reload($eProof);

		}

		$this->assertTrue($cProof[1]['duplicateOf']->is($cProof[0]), 'contrôle du décor : le second dépôt est le doublon du premier');

		return [$cProof[0], $cProof[1]];

	}

	private function setRegime(string $accountingMode, bool $hasVat): void {

		// Sans FinancialYearLib : le cas ne lit que la tenue, que le formulaire de l'exercice change avec d'autres réglages
		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), [
			'accountingMode' => $accountingMode,
		]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setStructureHasVat($hasVat);

	}

	private function setDate(Proof $eProof, string $date): void {

		$eProof['date'] = $date;

		ProofLib::update($eProof, ['date']);

	}

	private function setFinancialYear(string $hash, \financialYear\FinancialYear $eFinancialYear): void {

		// Sans OperationLib, pour la même raison que setDocument() : le cas ne lit que l'exercice
		\journal\Operation::model()
			->whereHash($hash)
			->update(['financialYear' => $eFinancialYear]);

	}

	private function createThirdParty(string $name): \thirdParty\ThirdParty {

		$eThirdParty = new \thirdParty\ThirdParty(['name' => $name]);

		\thirdParty\ThirdPartyLib::create($eThirdParty); // Sans build() : il ne vérifierait que le nom, requis et unique, que uniqid() rend unique.

		return $eThirdParty;

	}

	private function setThirdParty(string $hash, \thirdParty\ThirdParty $eThirdParty): void {

		// Sans OperationLib, pour la même raison que setDocument()
		\journal\Operation::model()
			->whereHash($hash)
			->update(['thirdParty' => $eThirdParty]);

	}

	private function getIds(string $hash): array {

		return \journal\Operation::model()
			->select('id')
			->whereHash($hash)
			->getColumn('id');

	}

	private function depositNumbered(string $number): Proof {

		$eProof = $this->depositOk();
		$eProof['number'] = $number;

		ProofLib::update($eProof, ['number']);

		return $eProof;

	}

	/** Une écriture rattachée au justificatif puis détachée, dont la pièce est ensuite saisie au numéro du justificatif. */
	private function cite(Proof $eProof): string {

		$hash = $this->createOperationGroup(42.0, 'Écriture de ProofDocumented');

		$this->attachOperation($eProof, $hash);

		$documents = $this->getDocuments($hash);

		$eProofOperation = Operation::model()
			->select(['id', 'proof', 'hash'])
			->whereProof($eProof)
			->whereHash($hash)
			->get();

		OperationLib::delete($eProofOperation);

		// Le détachement efface le numéro qu'il avait recopié (`DocumentFill`), la pièce citée est donc saisie
		// de nouveau sur les écritures, comme à la main
		$this->setDocument($hash, $documents[0]);

		return $hash;

	}

	private function setDocument(string $hash, string $document): void {

		// Sans OperationLib : la pièce s'écrit par la saisie de l'écriture, qui demande le formulaire entier, et
		// le cas ne lit que la colonne
		\journal\Operation::model()
			->whereHash($hash)
			->update(['document' => $document]);

	}

	private function getDocuments(string $hash): array {

		return array_values(array_unique(\journal\Operation::model()
			->select('document')
			->whereHash($hash)
			->getColumn('document')));

	}

}
?>
