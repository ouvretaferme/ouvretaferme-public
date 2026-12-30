<?php
namespace journal;

/**
 * Au livre des recettes, l'alerte des immobilisations (« n achats d'investissement n'ont pas encore de fiche ») et
 * les lignes du livre qui portent les gestes de la fiche désignent les mêmes écritures, `OperationLib::getWithoutAsset()`.
 * Signalé en production : trois achats au 2154, figés par une déclaration de TVA, comptés par l'alerte, sans aucun
 * geste sur l'onglet où son bouton mène, alors que la structure avait déjà saisi leurs fiches.
 *
 * Le test fixe aussi que la fiche et le rattachement aboutissent sur une écriture figée, par une déclaration de TVA
 * ou par la clôture : ni l'un ni l'autre ne modifie l'écriture.
 *
 * Lancement : dev/test package=journal file=CashReceiptsBookAsset
 */
class CashReceiptsBookAssetTest extends \account\AccountingTest {

	const DECLARATION = 999999999;

	private \user\User $eUserInitial;

	/** Les gestes de l'écran et la garde de la route lisent le droit de l'utilisateur connecté (`Operation::canWrite()`) */
	public function setUp(): void {

		parent::setUp();

		$this->eUserInitial = \user\ConnectionLib::getOnline();

		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	/**
	 * Chaque écriture testée, dans les deux tenues et avec ou sans TVA : ce que l'alerte compte, et ce que le livre
	 * propose de rattacher.
	 */
	public function testBookOffersWhatTheAlertCounts(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ' avec TVA' : ' sans TVA');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$eFinancialYear = $this->setRegime($this->currentFinancialYear(), $accountingMode, $hasVat);

			$cases = [
				'achat figé par une déclaration' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, frozen: TRUE), TRUE, TRUE],
				'achat à saisir' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT), TRUE, TRUE],
				'avoir sur un achat' => [$this->createLine($eFinancialYear, '21540000', Operation::CREDIT), TRUE, TRUE],
				'achat déjà rattaché' => [$this->attachToNewAsset($this->createLine($eFinancialYear, '21540000', Operation::DEBIT)), FALSE, FALSE],
				'titre de participation' => [$this->createLine($eFinancialYear, '26100000', Operation::DEBIT), TRUE, TRUE],
				// Le livre des recettes ne donne pas de fiche à une subvention (`Operation::acceptAssetLink()`)
				'subvention' => [$this->createLine($eFinancialYear, '13100000', Operation::CREDIT), $isCashReceipts === FALSE, FALSE],
				// Dans les deux tenues, une dépréciation ne se rattache pas : elle se constate depuis la fiche du bien
				'dépréciation' => [$this->createLine($eFinancialYear, '29100000', Operation::CREDIT), FALSE, FALSE],
				'immobilisation en cours' => [$this->createLine($eFinancialYear, '23100000', Operation::DEBIT), FALSE, FALSE],
				// Rattachables (`Operation::acceptAttachAsset()`), le rattrapage d'une charge en comptabilité et le produit de
				// cession dans les deux tenues, mais l'alerte ne les compte pas : la ligne du livre ne porte pas les gestes
				'petit équipement' => [$this->createLine($eFinancialYear, '60630000', Operation::DEBIT), FALSE, FALSE],
				'produit de cession' => [$this->createLine($eFinancialYear, '75700000', Operation::CREDIT), FALSE, FALSE],
			];

			$alertIds = OperationLib::getWithoutAsset($eFinancialYear)->getIds();
			$offeredIds = $this->getOfferedIds($eFinancialYear);

			foreach($cases as $case => [$eOperation, $isCounted, $isOffered]) {

				$this->assertEquals($isCounted, in_array($eOperation['id'], $alertIds), $regime.', '.$case.' : comptée par l\'alerte');

				// Le livre n'existe qu'au livre des recettes : en comptabilité, aucune de ses lignes ne s'affiche
				$this->assertEquals($isCashReceipts and $isOffered, in_array($eOperation['id'], $offeredIds), $regime.', '.$case.' : gestes proposés au livre');

				if($isCashReceipts) {
					$this->assertEquals(in_array($eOperation['id'], $alertIds), in_array($eOperation['id'], $offeredIds), $regime.', '.$case.' : l\'alerte et le livre désignent la même écriture');
				}

			}

			// Sur tout l'exercice, et non sur les seules écritures du test : chaque écriture comptée est proposée
			if($isCashReceipts) {
				$this->assertEquals([], array_values(array_diff($alertIds, $offeredIds)), $regime.' : aucune écriture comptée sans geste au livre');
				$this->assertEquals([], array_values(array_diff($offeredIds, $alertIds)), $regime.' : aucun geste au livre sur une écriture que l\'alerte ne compte pas');
			}

		});

	}

	/**
	 * La garde d'état du rattachement (`Operation::acceptAttachAssetState()`), celle de `/asset/:attach` et de
	 * `/asset/:doAttach` : une écriture figée se rattache, une écriture de la clôture ou d'une reprise non, et un
	 * produit de cession pas dans un exercice clos, où il réécrirait la sortie de la fiche.
	 */
	public function testAttachState(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ' avec TVA' : ' sans TVA');

			$eFinancialYear = $this->setRegime($this->currentFinancialYear(), $accountingMode, $hasVat);
			$eFinancialYearClosed = $this->setRegime($this->findFinancialYearByYear('2025'), $accountingMode, $hasVat);

			$cases = [
				'achat saisi' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT), TRUE],
				'achat figé par une déclaration' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, frozen: TRUE), TRUE],
				'achat d\'un exercice clos' => [$this->createLine($eFinancialYearClosed, '21540000', Operation::DEBIT), TRUE],
				'à-nouveau' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, hashLetter: JournalSetting::HASH_LETTER_RETAINED), FALSE],
				'écriture de la clôture' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, hashLetter: JournalSetting::HASH_LETTER_ACCRUAL), FALSE],
				// La validation passe devant ces raisons dans `getWriteRefusal()` : la garde les lit chacune
				'achat validé' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, validated: TRUE), TRUE],
				'à-nouveau validé' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, hashLetter: JournalSetting::HASH_LETTER_RETAINED, validated: TRUE), FALSE],
				'écriture de la clôture validée' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, hashLetter: JournalSetting::HASH_LETTER_ACCRUAL, validated: TRUE), FALSE],
				'ouverture reprise d\'un FEC' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, hashLetter: JournalSetting::HASH_LETTER_FEC_IMPORT, isOpening: TRUE), FALSE],
				'ouverture reprise d\'un FEC, validée' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, hashLetter: JournalSetting::HASH_LETTER_FEC_IMPORT, validated: TRUE, isOpening: TRUE), FALSE],
				'écriture reprise d\'un FEC' => [$this->createLine($eFinancialYear, '21540000', Operation::DEBIT, hashLetter: JournalSetting::HASH_LETTER_FEC_IMPORT), TRUE],
				'produit de cession' => [$this->createLine($eFinancialYear, '75700000', Operation::CREDIT), TRUE],
				'produit de cession figé par une déclaration' => [$this->createLine($eFinancialYear, '75700000', Operation::CREDIT, frozen: TRUE), TRUE],
				'produit de cession d\'un exercice clos' => [$this->createLine($eFinancialYearClosed, '75700000', Operation::CREDIT), FALSE],
			];

			foreach($cases as $case => [$eOperation, $expected]) {
				$this->assertEquals($expected, $eOperation->acceptAttachAssetState(), $regime.', '.$case);
			}

		});

	}

	/** Le rattachement et la fiche sur une écriture figée par une déclaration de TVA, dans l'exercice ouvert. */
	public function testFrozenByDeclarationAttachesAndCreates(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ' avec TVA' : ' sans TVA');

			$eFinancialYear = $this->setRegime($this->currentFinancialYear(), $accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, '21540000', Operation::DEBIT, frozen: TRUE);

			$this->assertFrozenAttachesAndCreates($eFinancialYear, $eOperation, $regime.', figée par une déclaration');

		});

	}

	/** Le rattachement et la fiche sur une écriture d'un exercice clos. */
	public function testFrozenByClosingAttachesAndCreates(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ' avec TVA' : ' sans TVA');

			$eFinancialYear = $this->findFinancialYearByYear('2025');
			$this->assertEquals(TRUE, $eFinancialYear->isClosed(), 'l\'exercice 2025 est clos');

			$eFinancialYear = $this->setRegime($eFinancialYear, $accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, '21540000', Operation::DEBIT);

			$this->assertFrozenAttachesAndCreates($eFinancialYear, $eOperation, $regime.', exercice clos');

		});

	}

	/**
	 * Une dépense complémentaire (ADD) augmente la valeur de la fiche : la route la refuse sur une écriture d'un
	 * exercice clos (`OperationAsset::operation.closedAdd`), le panneau ne la propose plus, et la justification (MATCH)
	 * reste ouverte. Dans l'exercice courant, ADD reste possible.
	 */
	public function testAddRefusedInClosedYear(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ' avec TVA' : ' sans TVA');

			$eFinancialYearClosed = $this->findFinancialYearByYear('2025');
			$this->assertEquals(TRUE, $eFinancialYearClosed->isClosed(), 'l\'exercice 2025 est clos');

			foreach([
				'exercice clos' => [$this->setRegime($eFinancialYearClosed, $accountingMode, $hasVat), FALSE],
				'exercice courant' => [$this->setRegime($this->currentFinancialYear(), $accountingMode, $hasVat), TRUE],
			] as $case => [$eFinancialYear, $acceptAdd]) {

				\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYear;

				$eOperation = $this->createLine($eFinancialYear, '21540000', Operation::DEBIT);

				$this->assertEquals($acceptAdd, $eOperation->acceptAttachAssetAdd(), $regime.', '.$case.' : le panneau propose la dépense complémentaire');

				$eAsset = $this->buildAsset($eFinancialYear);
				\asset\AssetLib::create($eAsset);

				foreach([OperationAsset::ADD => $acceptAdd, OperationAsset::MATCH => TRUE] as $mode => $accepted) {

					$fw = new \FailWatch();

					new OperationAsset()->build(['mode', 'asset', 'operation', 'amount'], [
						'mode' => $mode,
						'asset' => $eAsset['id'],
						'operation' => $eOperation['id'],
						'amount' => 100.0,
					]);

					$this->assertEquals($accepted, $fw->has('OperationAsset::operation.closedAdd') === FALSE, $regime.', '.$case.', '.$mode.' : la route accepte le rattachement, lu : '.json_encode($fw->get()));

				}

			}

		});

	}

	/**
	 * L'écriture est figée (`acceptWrite()` faux), la garde de `/asset/:doAttach` (`canWrite`, `acceptAttachAssetState`,
	 * `acceptAttachAsset`) la laisse passer, et les deux écritures aboutissent : le lien rattaché, puis la fiche créée
	 * depuis une seconde écriture figée. L'écriture elle-même ne change pas.
	 */
	private function assertFrozenAttachesAndCreates(\financialYear\FinancialYear $eFinancialYear, Operation $eOperation, string $message): void {

		\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYear;

		$this->assertEquals(FALSE, $eOperation->acceptWrite(), $message.' : l\'écriture ne se modifie plus');
		$this->assertEquals(TRUE, $eOperation->canWrite() and $eOperation->acceptAttachAssetState() and $eOperation->acceptAttachAsset(), $message.' : la garde du rattachement la laisse passer');

		$before = $this->readOperation($eOperation);

		$this->attachToNewAsset($eOperation);

		$this->assertEquals(100.0, (float)OperationAsset::model()->whereOperation($eOperation)->getValue(new \Sql('SUM(amount)', 'float')), $message.' : le rattachement est écrit');
		$this->assertEquals($before, $this->readOperation($eOperation), $message.' : l\'écriture rattachée est inchangée');

		$eOperationCreate = OperationLib::getById($this->createLine($eFinancialYear, '21540000', Operation::DEBIT, frozen: str_contains($message, 'déclaration'))['id']);
		$eOperationCreate = OperationLib::getByIdWithElements($eOperationCreate['id']);

		$this->assertEquals(TRUE, $eOperationCreate->acceptCreateAsset(), $message.' : la fiche se crée depuis l\'écriture');

		$before = $this->readOperation($eOperationCreate);

		$eAsset = $this->buildAsset($eFinancialYear);
		$eAsset['eOperation'] = $eOperationCreate;

		\asset\AssetLib::create($eAsset);

		$this->assertEquals($eAsset['id'], OperationAsset::model()->whereOperation($eOperationCreate)->getValue('asset')?->offsetGet('id'), $message.' : la fiche créée porte l\'écriture');
		$this->assertEquals($before, $this->readOperation($eOperationCreate), $message.' : l\'écriture de la fiche créée est inchangée');

	}

	/** Les lignes du livre qui portent les gestes, par le chemin de l'écran (`CashReceiptsBookUi::getAssetItems()`). */
	private function getOfferedIds(\financialYear\FinancialYear $eFinancialYear): array {

		$book = CashReceiptsBookLib::getBookByFinancialYear($eFinancialYear, CashReceiptsBookLib::buildSearch($eFinancialYear, []), withActions: TRUE);

		$ids = [];

		foreach(CashReceiptsBookLib::SECTIONS as $section) {
			foreach($book[$section]['cOperation'] as $eOperation) {
				if($eOperation['needsAsset'] and $eOperation->assertAttachAsset()) {
					$ids[] = $eOperation['id'];
				}
			}
		}

		return $ids;

	}

	private function readOperation(Operation $eOperation): array {

		$values = Operation::model()
			->select(['accountLabel', 'amount', 'type', 'date', 'description', 'vatDeclaration', 'number', 'updatedAt'])
			->whereId($eOperation['id'])
			->get()
			->getArrayCopy();

		return array_map(fn($value) => ($value instanceof \Element) ? ($value['id'] ?? NULL) : $value, $values);

	}

	/**
	 * Une fiche mise en service dans un exercice clos se reprend à l'ouverture de l'exercice courant : sans reprise,
	 * la création la refuse (`Asset::startDate.closed`), au formulaire comme ici.
	 */
	private function buildAsset(\financialYear\FinancialYear $eFinancialYear): \asset\Asset {

		$eAsset = new \asset\Asset();

		$fw = new \FailWatch();

		$eAsset->build(\asset\AssetLib::getPropertiesCreate(), [
			'accountNumber' => '2154',
			'accountLabel' => '21540000',
			'description' => 'TEST fiche depuis le livre',
			'value' => 100.0,
			'acquisitionVat' => FALSE,
			'residualValue' => 0.0,
			'acquisitionDate' => $eFinancialYear['startDate'],
			'startDate' => $eFinancialYear['startDate'],
			'economicMode' => \asset\Asset::LINEAR,
			'economicDuration' => 60,
			'fiscalMode' => \asset\Asset::LINEAR,
			'fiscalDuration' => 60,
			'isExcess' => FALSE,
			'resumeDate' => $eFinancialYear->isClosed() ? $this->currentFinancialYear()['startDate'] : NULL,
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Fiche refusée : '.json_encode($fw->get())));

		return $eAsset;

	}

	/** Une fiche neuve, puis le rattachement de l'écriture par le chemin du panneau (`build()` puis `AssetLib::attach()`). */
	private function attachToNewAsset(Operation $eOperation): Operation {

		\structure\Structure::getConnected()['eFinancialYear'] = $eOperation['financialYear'];

		$eAsset = $this->buildAsset($eOperation['financialYear']);

		\asset\AssetLib::create($eAsset);

		$fw = new \FailWatch();

		$eOperationAsset = new OperationAsset();
		$eOperationAsset->build(['mode', 'asset', 'operation', 'amount'], [
			'mode' => OperationAsset::MATCH,
			'asset' => $eAsset['id'],
			'operation' => $eOperation['id'],
			'amount' => 100.0,
		]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Rattachement refusé : '.json_encode($fw->get())));

		\asset\AssetLib::attach($eOperationAsset);

		return OperationLib::getByIdWithElements($eOperation['id']);

	}

	private function currentFinancialYear(): \financialYear\FinancialYear {

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ouvert courant sur la structure de référence #'.static::STRUCTURE);
		}

		return $eFinancialYear;

	}

	/**
	 * Une écriture seule, relue comme l'écran la lit. Par `createCollection()`, chemin des imports, qui ne repose pas
	 * l'état de l'exercice : le test pose aussi une écriture dans un exercice clos. Une écriture figée l'est comme au
	 * dépôt d'une déclaration, qui pose `vatDeclaration` ; une écriture validée porte un numéro, comme après
	 * `lockUntilDate()` ou la clôture, qui numérotent aussi les à-nouveaux et les ouvertures reprises d'un FEC.
	 */
	private function createLine(\financialYear\FinancialYear $eFinancialYear, string $accountLabel, string $type, bool $frozen = FALSE, string $hashLetter = JournalSetting::HASH_LETTER_WRITE, bool $validated = FALSE, bool $isOpening = FALSE): Operation {

		$eOperation = new Operation([
			'financialYear' => $eFinancialYear,
			'date' => $eFinancialYear['startDate'],
			'accountNumber' => rtrim($accountLabel, '0'),
			'accountLabel' => $accountLabel,
			'journalCode' => JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_OD),
			'hash' => OperationLib::generateHash($hashLetter),
			'description' => 'TEST fiche depuis le livre',
			'type' => $type,
			'amount' => 100.0,
			'isOpening' => $isOpening,
		]);

		OperationLib::createCollection(new \Collection([$eOperation]));

		$eOperation = OperationLib::getByHash($eOperation['hash'])->first();

		if($frozen) {
			Operation::model()->whereId($eOperation['id'])->update(['vatDeclaration' => self::DECLARATION]);
		}

		if($validated) {
			Operation::model()->whereId($eOperation['id'])->update(['number' => 999999]);
		}

		return OperationLib::getByIdWithElements($eOperation['id']);

	}

	private function setRegime(\financialYear\FinancialYear $eFinancialYear, string $accountingMode, bool $hasVat): \financialYear\FinancialYear {

		$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

		$this->assertEquals($hasVat, $this->eStructure->conf()['hasVat'], $accountingMode.' : le produit lit l\'assujettissement annoncé');

		return \financialYear\FinancialYearLib::getById($eFinancialYear['id']);

	}

}
