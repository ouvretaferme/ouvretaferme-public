<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * La TVA de l'achat sur une fiche créée depuis une écriture. La réponse à « TVA déduite lors de l'acquisition ? » était
 * remplacée par la présence d'une ligne 4456 dans la pièce : une fiche créée depuis un virement entre comptes
 * d'immobilisation, où il n'y a jamais de TVA, naissait à « Non » quoi que la structure ait répondu.
 *
 * Une TVA déductible prouve la déduction quand elle est celle du bien. Sinon, la réponse de la structure est gardée
 * (CGI, art. 261, 3, 1°, a ; repris au 1er janvier 2027 par CIBS, art. L213-80). Un virement ne dit pas non plus quand le
 * bien a été acheté : le formulaire ne propose aucune date, sauf à la mise en service d'une immobilisation en cours, que
 * le virement date.
 *
 * Chaque cas joue la page, son formulaire ou son envoi. Décor : F1, celui de `SaleFixtureTest`.
 *
 * Lancement : dev/test package=asset file=AcquisitionVat
 */
class AcquisitionVatTest extends SaleFixtureTest {

	use \structure\PageReplayFixture;

	private const LABEL_FROM = '21820000';
	private const LABEL_TO = '21540000';
	private const LABEL_GRANT = '13100000';
	private const LABEL_IN_PROGRESS = '23100000';
	private const LABEL_ADVANCE = '23800000';

	/** Les trois réponses du formulaire, et ce que la fiche garde de chacune. */
	private const ANSWERS = ['1' => TRUE, '0' => FALSE, '' => NULL];

	public function testATransferKeepsTheAnswer(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegimeWithLabel($accountingMode, $hasVat);

			foreach(self::ANSWERS as $answer => $expected) {

				$eOperation = $this->createTransfer();
				$eAsset = $this->createAssetFrom($eOperation, $accountingMode, (string)$answer);

				$this->assertEquals($hasVat ? $expected : FALSE, $eAsset['acquisitionVat'], $regime.', réponse « '.$answer.' » : '.($hasVat ? 'la fiche née d\'un virement la garde' : 'aucune TVA n\'a pu être déduite'));

			}

		});

	}

	/** La structure est en franchise au jour du virement, et ne l'était pas au jour de l'achat, que la fiche porte. */
	public function testATransferIsNotJudgedAtItsOwnDate(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachLiableMode(function(string $accountingMode) {

			$regime = $this->setRegimeWithLabel($accountingMode, FALSE);
			\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', TRUE, '2020-01-01');

			$dateBefore = date('Y-m-d', strtotime($this->eFinancialYear()['startDate'].' - 6 months'));

			$eAsset = $this->createAssetFrom($this->createTransfer(), $accountingMode, '1', $dateBefore);

			$this->assertEquals($dateBefore, $eAsset['acquisitionDate'], $regime.' : la date saisie est celle de l\'achat');
			$this->assertEquals(TRUE, $eAsset['acquisitionVat'], $regime.' : la TVA déduite avant la franchise reste déduite');

			$eAsset = $this->createAssetFrom($this->createTransfer(), $accountingMode, '1');

			$this->assertEquals(FALSE, $eAsset['acquisitionVat'], $regime.' : un achat fait en franchise n\'a déduit aucune TVA');

		});

	}

	/** La structure devient assujettie en cours d'exercice, après le virement : la question reste posée à l'ouverture. */
	public function testTheFormDoesNotJudgeATransferAtItsOwnDate(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachLiableMode(function(string $accountingMode) {

			$regime = $this->setRegimeWithLabel($accountingMode, FALSE);
			\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', TRUE, date('Y-m-d', strtotime($this->eFinancialYear()['startDate'].' + 6 months')));

			$this->assertEquals(FALSE, $this->openForm($this->createPurchase([[self::LABEL_TO, 1000.0, NULL]]))['hasVatAcquisition'], $regime.' : un achat du même jour est fait en franchise');
			$this->assertEquals(TRUE, $this->openForm($this->createTransfer())['hasVatAcquisition'], $regime.' : un virement ne dit pas que la structure était en franchise à l\'achat');

		});

	}

	/** Une subvention n'a pas de TVA : la réponse est « Non », et la note de l'achat sans TVA ne la concerne pas. */
	public function testAGrantHasNoVat(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegimeWithLabel($accountingMode, $hasVat);

			$eAsset = $this->openForm($this->createGrant());

			$this->assertEquals(FALSE, $eAsset['acquisitionVat'], $regime.' : le formulaire montre « Non »');
			$this->assertEquals(TRUE, $eAsset['isAcquisitionVatKnown'], $regime.' : sans poser la question');
			$this->assertEquals([FALSE, FALSE], [$eAsset['isPurchaseWithoutVat'], $eAsset['isPurchaseVatUnlinked']], $regime.' : et ne parle pas d\'achat');

			// Le registre du livre des recettes refuse la fiche d'une subvention, ce que joue CashReceiptsAsset
			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				return;
			}

			$eAsset = $this->sendForm(['operation' => $this->createGrant()['id']], $accountingMode, '1', accountLabel: self::LABEL_GRANT);

			$this->assertEquals(TRUE, $eAsset['isGrant'], $regime.' : la fiche est celle d\'une subvention');
			$this->assertEquals(FALSE, $eAsset['acquisitionVat'], $regime.' : la fiche dit « Non » quoi que la structure ait répondu');

		});

	}

	public function testTheFormProposesTheDateOfAPurchaseOnly(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegimeWithLabel($accountingMode, $hasVat);

			$eOperation = $this->createPurchase([[self::LABEL_TO, 1000.0, NULL]]);
			$eAsset = $this->openForm($eOperation);

			$this->assertEquals([$eOperation['date'], $eOperation['date']], $this->getFormDates($eOperation), $regime.' : un achat propose sa date à l\'acquisition et à la mise en service');
			$this->assertEquals([0, 0], $this->countDateNotes($eOperation), $regime.' : sans note sous les dates');
			$this->assertEquals(FALSE, $eAsset['isReclassified'], $regime.' : un achat n\'est pas un changement de compte');
			$this->assertEquals([$hasVat, FALSE], [$eAsset['isPurchaseWithoutVat'], $eAsset['isPurchaseVatUnlinked']], $regime.' : un achat sans TVA est signalé si la structure était assujettie');

			$eOperation = $this->createTransfer();
			$eAsset = $this->openForm($eOperation);

			$this->assertEquals(['', ''], $this->getFormDates($eOperation), $regime.' : un virement ne propose aucune date');
			$this->assertEquals([1, 0], $this->countDateNotes($eOperation), $regime.' : une note sous la date d\'acquisition dit laquelle donner');
			$this->assertEquals(TRUE, $eAsset['isReclassified'], $regime.' : le formulaire demande la date d\'achat du bien');
			$this->assertEquals([FALSE, FALSE], [$eAsset['isPurchaseWithoutVat'], $eAsset['isPurchaseVatUnlinked']], $regime.' : et ne dit rien de la TVA de l\'écriture');

		});

	}

	/**
	 * Un virement qui solde une immobilisation en cours est daté de la mise en service, et ne dit rien de la TVA de ses achats.
	 * Un virement qui solde aussi un autre compte d'immobilisation reste un changement de compte.
	 */
	public function testACommissioningProposesItsDate(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$regime = $this->setRegimeWithLabel(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$commissionings = [
				'un compte 23' => [[self::LABEL_IN_PROGRESS, 1000.0]],
				'des avances au compte 238' => [[self::LABEL_ADVANCE, 1000.0]],
				'un compte 23 et des avances' => [[self::LABEL_IN_PROGRESS, 700.0], [self::LABEL_ADVANCE, 300.0]],
			];

			foreach($commissionings as $settled => $lines) {

				$eOperation = $this->createEntry([
					[self::LABEL_TO, \journal\Operation::DEBIT, 1000.0],
					...array_map(fn(array $line) => [$line[0], \journal\Operation::CREDIT, $line[1]], $lines),
				]);
				$eAsset = $this->openForm($eOperation);

				$this->assertEquals([$eOperation['date'], $eOperation['date']], $this->getFormDates($eOperation), $regime.', '.$settled.' : la mise en service propose sa date');
				$this->assertEquals([0, 1], $this->countDateNotes($eOperation), $regime.', '.$settled.' : une note sous la date de mise en service dit de la changer si elle est tardive');
				$this->assertEquals([TRUE, FALSE], [$eAsset['isCommissioning'], $eAsset['isReclassified']], $regime.', '.$settled.' : et le formulaire dit d\'où elle vient');
				$this->assertEquals([FALSE, FALSE, FALSE], [$eAsset['isAcquisitionVatKnown'], $eAsset['isPurchaseWithoutVat'], $eAsset['isPurchaseVatUnlinked']], $regime.', '.$settled.' : la question est posée, sans rien dire de l\'écriture');

			}

			foreach(self::ANSWERS as $answer => $expected) {

				$eAsset = $this->createAssetFrom($this->createTransfer(self::LABEL_IN_PROGRESS), \financialYear\FinancialYear::ACCOUNTING, (string)$answer);

				$this->assertEquals($hasVat ? $expected : FALSE, $eAsset['acquisitionVat'], $regime.', réponse « '.$answer.' » : '.($hasVat ? 'la fiche mise en service la garde' : 'aucune TVA n\'a pu être déduite'));

			}

			$eOperation = $this->createEntry([
				[self::LABEL_TO, \journal\Operation::DEBIT, 1000.0],
				[self::LABEL_IN_PROGRESS, \journal\Operation::CREDIT, 400.0],
				[self::LABEL_FROM, \journal\Operation::CREDIT, 600.0],
			]);

			$this->assertEquals(['', ''], $this->getFormDates($eOperation), $regime.' : un virement qui solde aussi un autre compte ne propose aucune date');
			$this->assertEquals(TRUE, $this->openForm($eOperation)['isReclassified'], $regime.' : et le formulaire demande celle de l\'achat');

		}

	}

	/** Une immobilisation en cours n'a pas de date d'acquisition : c'est au jour de l'écriture qu'une TVA a pu être déduite. */
	public function testAPurchaseInProgressIsJudgedAtTheDateOfItsEntry(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$regime = $this->setRegimeWithLabel(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			$eAsset = $this->openForm($this->createPurchase([[self::LABEL_IN_PROGRESS, 1000.0, NULL]]));

			$this->assertEquals([$hasVat ? NULL : FALSE, $hasVat === FALSE], [$eAsset['acquisitionVat'], $eAsset['isAcquisitionVatKnown']], $regime.' : '.($hasVat ? 'la question est posée' : 'le formulaire montre « Non »'));

			foreach(self::ANSWERS as $answer => $expected) {

				$eOperation = $this->createPurchase([[self::LABEL_IN_PROGRESS, 1000.0, NULL]]);
				$eAsset = $this->sendForm(['operation' => $eOperation['id']], \financialYear\FinancialYear::ACCOUNTING, (string)$answer, accountLabel: self::LABEL_IN_PROGRESS);

				$this->assertEquals([NULL, Asset::WAITING], [$eAsset['acquisitionDate'], $eAsset['status']], $regime.' : la fiche est celle d\'une immobilisation en cours');
				$this->assertEquals($hasVat ? $expected : FALSE, $eAsset['acquisitionVat'], $regime.', réponse « '.$answer.' » : '.($hasVat ? 'la fiche la garde' : 'aucune TVA n\'a pu être déduite'));

			}

			// Un virement vers le compte 23 n'est pas un achat : sa date ne juge pas la réponse
			$eOperation = $this->createEntry([
				[self::LABEL_IN_PROGRESS, \journal\Operation::DEBIT, 1000.0],
				[self::LABEL_FROM, \journal\Operation::CREDIT, 1000.0],
			]);

			$this->assertEquals(FALSE, $this->openForm($eOperation)['isAcquisitionVatKnown'], $regime.' : la question d\'un virement vers le compte 23 est posée');
			$this->assertEquals(TRUE, $this->sendForm(['operation' => $eOperation['id']], \financialYear\FinancialYear::ACCOUNTING, '1', accountLabel: self::LABEL_IN_PROGRESS)['acquisitionVat'], $regime.' : et sa réponse est gardée');

		}

	}

	/** La structure devient assujettie en cours d'exercice : la date d'achat saisie est d'avant, celle de l'écriture d'après. */
	public function testTheVatOfTheEntryIsJudgedAtTheTypedDate(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachLiableMode(function(string $accountingMode) {

			$regime = $this->setRegimeWithLabel($accountingMode, FALSE);
			$dateSubject = $this->eFinancialYear()['startDate'];
			$dateBefore = date('Y-m-d', strtotime($dateSubject.' - 1 month'));

			\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', FALSE, '2020-01-01');
			\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', TRUE, $dateSubject);

			$this->assertEquals(TRUE, $this->createAssetFrom($this->createPurchase([[self::LABEL_TO, 1000.0, 200.0]]), $accountingMode, '1')['acquisitionVat'], $regime.' : la TVA de la pièce est déduite à la date de l\'écriture');
			$this->assertEquals(FALSE, $this->createAssetFrom($this->createPurchase([[self::LABEL_TO, 1000.0, 200.0]]), $accountingMode, '1', $dateBefore)['acquisitionVat'], $regime.' : et ne l\'est pas pour un achat fait en franchise');

		});

	}

	/** Le formulaire montre la réponse que l'envoi enregistrera quand la pièce la prouve, et n'en choisit aucune sinon. */
	public function testTheFormShowsTheAnswerTheVatProves(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegimeWithLabel($accountingMode, $hasVat);

			$entries = [
				'la TVA rattachée au bien' => [$this->createPurchase([[self::LABEL_TO, 1000.0, 200.0]]), $hasVat],
				'une TVA sans ligne désignée, le bien étant le seul achat' => [$this->createPurchase([[self::LABEL_TO, 1000.0, 200.0]], isLinked: FALSE), $hasVat],
				'la TVA d\'un autre bien' => [$this->createPurchase([[self::LABEL_TO, 1000.0, NULL], [self::LABEL_FROM, 1000.0, 200.0]]), FALSE],
				'aucune TVA' => [$this->createPurchase([[self::LABEL_TO, 1000.0, NULL]]), FALSE],
				'un virement' => [$this->createTransfer(), FALSE],
			];

			foreach($entries as $label => [$eOperation, $isProved]) {

				$eAsset = $this->openForm($eOperation);

				$this->assertEquals($isProved ? TRUE : NULL, $eAsset['acquisitionVat'], $regime.' : '.$label);
				$this->assertEquals($isProved, $eAsset['isAcquisitionVatKnown'], $regime.' : '.$label.', la question est '.($isProved ? 'remplacée par la réponse' : 'posée'));

			}

		});

	}

	/** Non assujettie, la structure n'a rien déduit, quoi que contienne la pièce : une saisie d'avant la franchise, un FEC. */
	public function testTheVatOfTheAssetProvesTheDeduction(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegimeWithLabel($accountingMode, $hasVat);

			$eOperation = $this->createPurchase([[self::LABEL_TO, 1000.0, 200.0]]);

			$eAsset = $this->openForm($eOperation);

			$this->assertEquals([FALSE, FALSE], [$eAsset['isPurchaseWithoutVat'], $eAsset['isPurchaseVatUnlinked']], $regime.' : la TVA du bien est dans la pièce');

			foreach(self::ANSWERS as $answer => $expected) {

				$eOperation = $this->createPurchase([[self::LABEL_TO, 1000.0, 200.0]]);

				$this->assertEquals($hasVat, $this->createAssetFrom($eOperation, $accountingMode, (string)$answer)['acquisitionVat'], $regime.', réponse « '.$answer.' » : '.($hasVat ? 'la TVA rattachée au bien l\'emporte' : 'aucune TVA n\'a pu être déduite'));

			}

		});

	}

	/** Un véhicule de tourisme sans TVA déduite et une remorque qui en a une, sur la même facture. */
	public function testTheVatOfAnotherLineProvesNothing(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachLiableMode(function(string $accountingMode) {

			$regime = $this->setRegimeWithLabel($accountingMode, TRUE);

			$eOperation = $this->createPurchase([[self::LABEL_TO, 1000.0, NULL], [self::LABEL_FROM, 1000.0, 200.0]]);

			$eAsset = $this->openForm($eOperation);

			$this->assertEquals([FALSE, TRUE], [$eAsset['isPurchaseWithoutVat'], $eAsset['isPurchaseVatUnlinked']], $regime.' : la pièce a une TVA, qui n\'est pas rattachée au bien');

			foreach(self::ANSWERS as $answer => $expected) {

				$eOperation = $this->createPurchase([[self::LABEL_TO, 1000.0, NULL], [self::LABEL_FROM, 1000.0, 200.0]]);

				$this->assertEquals($expected, $this->createAssetFrom($eOperation, $accountingMode, (string)$answer)['acquisitionVat'], $regime.', réponse « '.$answer.' » : la TVA d\'un autre bien ne la remplace pas');

			}

		});

	}

	/** Un FEC importé ne rattache pas toujours la TVA à sa ligne. */
	public function testAnUnlinkedVatProvesTheDeductionOfASinglePurchase(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachLiableMode(function(string $accountingMode) {

			$regime = $this->setRegimeWithLabel($accountingMode, TRUE);

			$purchases = [
				'le seul bien de la pièce' => [[[self::LABEL_TO, 1000.0, 200.0]], TRUE],
				'un autre bien dans la pièce' => [[[self::LABEL_TO, 1000.0, 200.0], [self::LABEL_FROM, 500.0, NULL]], FALSE],
				'une charge dans la pièce' => [[[self::LABEL_TO, 1000.0, 200.0], ['62400000', 50.0, NULL]], FALSE],
			];

			foreach($purchases as $label => [$lines, $expected]) {

				$eOperation = $this->createPurchase($lines, isLinked: FALSE);

				$this->assertEquals($expected === FALSE, $this->openForm($eOperation)['isPurchaseVatUnlinked'], $regime.' : '.$label.', la question '.($expected ? 'ne dit rien de la pièce' : 'dit que la TVA n\'est pas rattachée au bien'));
				$this->assertEquals($expected, $this->createAssetFrom($eOperation, $accountingMode, '0')['acquisitionVat'], $regime.' : '.$label);

			}

		});

	}

	/** Une TVA rendue par un avoir passé dans la même pièce n'est pas une déduction. */
	public function testAVatAtTheCreditProvesNothing(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachLiableMode(function(string $accountingMode) {

			$regime = $this->setRegimeWithLabel($accountingMode, TRUE);

			$eOperation = $this->createEntry([
				[self::LABEL_TO, \journal\Operation::DEBIT, 1000.0],
				['44566000', \journal\Operation::CREDIT, 200.0],
				['40100000', \journal\Operation::CREDIT, 800.0],
			]);

			$this->assertEquals(FALSE, $this->createAssetFrom($eOperation, $accountingMode, '0')['acquisitionVat'], $regime.' : la réponse est gardée');

		});

	}

	/** Une TVA qui attend, sur une facture à recevoir ou jusqu'au paiement, n'est pas encore déduite. */
	public function testAWaitingVatProvesNothing(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachLiableMode(function(string $accountingMode) {

			$regime = $this->setRegimeWithLabel($accountingMode, TRUE);

			foreach(['44586000', '44589000'] as $accountLabel) {

				$createOperation = fn() => $this->createEntry([
					[self::LABEL_TO, \journal\Operation::DEBIT, 1000.0],
					[$accountLabel, \journal\Operation::DEBIT, 200.0, 0],
					['40100000', \journal\Operation::CREDIT, 1200.0],
				]);

				$this->assertEquals(TRUE, $this->openForm($createOperation())['isPurchaseWithoutVat'], $regime.', TVA au '.$accountLabel.' : l\'écriture ne déduit aucune TVA');
				$this->assertEquals(FALSE, $this->createAssetFrom($createOperation(), $accountingMode, '0')['acquisitionVat'], $regime.', TVA au '.$accountLabel.' : la réponse est gardée');

			}

		});

	}

	public function testAPurchaseWithoutVatKeepsTheAnswer(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegimeWithLabel($accountingMode, $hasVat);

			foreach(self::ANSWERS as $answer => $expected) {

				$eOperation = $this->createPurchase([[self::LABEL_TO, 1000.0, NULL]]);

				$this->assertEquals($hasVat ? $expected : FALSE, $this->createAssetFrom($eOperation, $accountingMode, (string)$answer)['acquisitionVat'], $regime.', réponse « '.$answer.' » : '.($hasVat ? 'la TVA a pu être déduite par une autre écriture' : 'aucune TVA n\'a pu être déduite'));

			}

		});

	}

	/**
	 * « Mettre en service » garde le « Oui » donné quand le bien était en cours, même si la structure n'est plus assujettie. Un
	 * « Non » est redemandé à une structure assujettie : la TVA d'un bien qui n'a pas encore servi peut être déduite quand il
	 * sert à des opérations taxées (CGI, ann. II, art. 207, IV, 2).
	 */
	public function testAnAssetPutIntoServiceKeepsItsFirstAnswer(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$regime = $this->setRegimeWithLabel(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			foreach([TRUE, FALSE, NULL] as $answer) {

				$isKnown = ($answer === TRUE or ($answer === FALSE and $hasVat === FALSE));
				$situation = $regime.', bien en cours à « '.array_search($answer, self::ANSWERS, TRUE).' »';

				foreach(self::ANSWERS as $answerSent => $expected) {

					$origin = ['assetInProgress' => $this->createAssetInProgress($answer)['id']];

					$eAsset = $this->openFormFrom($origin)['e'];

					$this->assertEquals([$answer, $isKnown], [$eAsset['acquisitionVat'], $eAsset['isAcquisitionVatKnown']], $situation.' : le formulaire '.($isKnown ? 'écrit la réponse' : 'la demande'));

					$eAsset = $this->sendForm($origin, \financialYear\FinancialYear::ACCOUNTING, (string)$answerSent);

					$this->assertEquals(match($answer) {
						TRUE => TRUE,
						FALSE => $hasVat ? $expected : FALSE,
						NULL => $expected,
					}, $eAsset['acquisitionVat'], $situation.', réponse « '.$answerSent.' » : ce que la fiche enregistre');

				}

			}

		}

	}

	/**
	 * La TVA d'un bien resté en cours a pu être déduite lors de ses achats : une modification de la fiche ne la juge pas à la
	 * mise en service, et la valeur se lit hors taxes quand elle l'a été.
	 */
	public function testAnUpdateKeepsTheAnswerOfTheAssetInProgress(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$regime = $this->setRegimeWithLabel(\financialYear\FinancialYear::ACCOUNTING, $hasVat);

			foreach([TRUE, FALSE, NULL] as $answer) {

				$eAssetInProgress = $this->createAssetInProgress($answer);
				$eAsset = $this->sendForm(['assetInProgress' => $eAssetInProgress['id']], \financialYear\FinancialYear::ACCOUNTING, $answer ? '1' : '0');

				$situation = $regime.', bien en cours à « '.array_search($answer, self::ANSWERS, TRUE).' »';
				$isJudged = ($answer === FALSE and $hasVat === FALSE);

				$form = $this->openUpdateForm($eAsset);

				$this->assertEquals(1, $this->countNotes($form['body'], 'acquisitionVat'), $situation.' : le formulaire ne reprend pas la réponse du bien en cours');
				$this->assertEquals([[1000.0], 0], $this->getFormValue($form['body']), $situation.' : la valeur, que les écritures ont soldée, est écrite et ne se saisit pas');

				$eAsset = $this->sendUpdate($eAsset, '1');

				$this->assertEquals($isJudged === FALSE, $eAsset['acquisitionVat'], $situation.' : « Oui » envoyé');
				$this->assertEquals($isJudged === FALSE, $this->getValueExcludingVat($eAsset), $situation.' : la valeur se lit '.($isJudged ? 'toutes taxes comprises' : 'hors taxes'));

				$eAsset = $this->sendUpdate($eAsset, '0');

				$this->assertEquals(FALSE, $eAsset['acquisitionVat'], $situation.' : la structure peut corriger pour « Non »');
				$this->assertEquals(FALSE, $this->getValueExcludingVat($eAsset), $situation.' : la valeur se lit alors toutes taxes comprises');

			}

			$eAsset = $this->createAssetFrom($this->createPurchase([[self::LABEL_TO, 1000.0, NULL]]), \financialYear\FinancialYear::ACCOUNTING, '1');

			$this->assertEquals([[1000.0], 1], $this->getFormValue($this->openUpdateForm($eAsset)['body']), $regime.' : la valeur d\'un achat se saisit');
			$this->assertEquals($hasVat, $this->sendUpdate($eAsset, '1')['acquisitionVat'], $regime.' : la fiche d\'un achat reste jugée à sa date');

		}

	}

	/** Une structure passée au livre des recettes en franchise voit et corrige encore la réponse d'un bien mis en service avant. */
	public function testTheAnswerOfAnAssetInProgressStaysVisibleInCashReceipts(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $answer) {

			$this->setRegimeWithLabel(\financialYear\FinancialYear::ACCOUNTING, FALSE);

			$eAsset = $this->sendForm(['assetInProgress' => $this->createAssetInProgress($answer)['id']], \financialYear\FinancialYear::ACCOUNTING, $answer ? '1' : '0');

			$regime = $this->setRegimeWithLabel(\financialYear\FinancialYear::CASH_RECEIPTS, FALSE);
			$situation = $regime.', bien en cours à « '.($answer ? 'Oui' : 'Non').' »';

			$isHidden = $this->isQuestionHidden($this->openUpdateForm($eAsset)['body']);

			$this->assertEquals($answer === FALSE, $isHidden, $situation.' : la question '.($answer ? 'se pose' : 'ne se pose pas'));
			$this->assertEquals($answer, $this->sendUpdate($eAsset, $answer ? '1' : '0', \financialYear\FinancialYear::CASH_RECEIPTS)['acquisitionVat'], $situation.' : et la réponse est gardée');

		}

	}

	/**
	 * À une date sans TVA, une autre réponse que « Non » donne « Non », et la réponse déjà enregistrée reste tant que la date
	 * d'acquisition ne change pas. À une date sans réponse sur la TVA, avant l'historique, chaque réponse est gardée.
	 */
	public function testTheAnswerIsReplacedOnlyWithoutVat(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegimeWithLabel($accountingMode, $hasVat);
			$dateOther = date('Y-m-d', strtotime($this->eFinancialYear()['startDate'].' + 1 day'));

			foreach(['connue' => $hasVat === FALSE, 'non renseignée' => FALSE] as $case => $isReplaced) {

				if($case === 'non renseignée') {
					$this->startHistoryLater($hasVat);
				}

				foreach(self::ANSWERS as $answer => $value) {

					$situation = $regime.', TVA '.$case.', « '.$answer.' »';
					$expected = $isReplaced ? FALSE : $value;

					$idBefore = $this->getLastId();
					$this->assertSaved($this->replayOnFinancialYear('doCreate', 'POST', $this->getInput($accountingMode, (string)$answer)));
					$eAsset = Asset::model()->select(Asset::getSelection())->whereId('>', $idBefore)->get();

					$this->assertEquals($expected, $eAsset['acquisitionVat'], $situation.' à la création');

					// La réponse d'avant que l'historique de la TVA soit corrigé
					Asset::model()->update($eAsset, ['acquisitionVat' => $value]);

					$input = $this->getInput($accountingMode, (string)$answer) + ['id' => (string)$eAsset['id']];

					$this->assertSaved($this->replayOnFinancialYear('doUpdate', 'POST', $input));
					$this->assertEquals($value, AssetLib::getById($eAsset['id'])['acquisitionVat'], $situation.', déjà enregistrée, reste');

					$this->assertSaved($this->replayOnFinancialYear('doUpdate', 'POST', ['acquisitionDate' => $dateOther, 'startDate' => $dateOther] + $input));
					$this->assertEquals($expected, AssetLib::getById($eAsset['id'])['acquisitionVat'], $situation.', à une autre date');

					// Le champ rapide de la fiche, une fois « Non » enregistré
					Asset::model()->update($eAsset, ['acquisitionVat' => FALSE]);

					$thrown = $this->replayQuick('doQuick', $eAsset, ['acquisitionVat' => (string)$answer]);

					// Sans choix sur la fiche, seul un envoi forgé ou une page restée ouverte y mène
					if($isReplaced) {
						$this->assertRefused($thrown, $situation.' : l\'envoi du champ rapide');
					} else {
						$this->assertSaved($thrown);
					}

					$this->assertEquals($expected, AssetLib::getById($eAsset['id'])['acquisitionVat'], $situation.' au champ rapide');

				}

			}

		});

	}

	/**
	 * L'écran montre ce qui s'enregistre. À une date où la structure n'était pas redevable, « Non » sans choix, sauf une autre réponse
	 * déjà enregistrée à cette date, qui reste tant que « Non » n'est pas choisi. À une date redevable ou sans réponse sur la TVA, et sans
	 * date, les trois choix. Le livre des recettes ne pose pas la question à une date sans TVA.
	 */
	public function testTheScreenShowsWhatIsSaved(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegimeWithLabel($accountingMode, $hasVat);
			$isHidden = ($hasVat === FALSE and $accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);
			$date = $this->eFinancialYear()['startDate'];

			$body = $this->openFormFrom([])['body'];

			$this->assertEquals([$isHidden, ['1', '0', ''], '', TRUE, FALSE], $this->getQuestion($body), $regime.' : une fiche neuve, sans date');
			$this->assertEquals($hasVat ? 'asked' : ($isHidden ? 'hidden' : 'not-subject'), $this->getStateAt($body, $date), $regime.' : une fiche neuve, à une date connue');
			$this->assertEquals('asked', $this->getStateAt($body, '2000-01-01'), $regime.' : une fiche neuve, avant l\'historique de la TVA');

			foreach(['connue' => $hasVat === FALSE and $isHidden === FALSE, 'non renseignée' => FALSE] as $case => $isNotSubject) {

				if($case === 'non renseignée') {
					$this->startHistoryLater($hasVat);
					$isHidden = FALSE;
				}

				$eAsset = $this->sendForm([], $accountingMode, '1');

				foreach(self::ANSWERS as $answer => $acquisitionVat) {

					$answer = (string)$answer;
					$situation = $regime.', TVA '.$case.', fiche à « '.$answer.' »';

					Asset::model()->update($eAsset, ['acquisitionVat' => $acquisitionVat]);

					$body = $this->openUpdateForm($eAsset)['body'];

					if($isNotSubject === FALSE) {
						$expected = [['1', '0', ''], $answer, TRUE, FALSE];
					} else if($acquisitionVat === FALSE) {
						$expected = [['0'], '0', FALSE, TRUE];
					} else {
						$expected = [$acquisitionVat ? ['1', '0'] : ['0', ''], $answer, FALSE, TRUE];
					}

					$this->assertEquals([$isHidden, ...$expected], $this->getQuestion($body), $situation.' : au formulaire');
					$this->assertEquals($isHidden ? NULL : ($isNotSubject === FALSE or $acquisitionVat !== FALSE), $this->hasQuick($eAsset), $situation.' : le champ rapide de la fiche');

					if($isHidden or ($isNotSubject and $acquisitionVat === FALSE)) {

						$this->assertRefused($this->replayQuick('quick', $eAsset, []), $situation.' : l\'ouverture du champ rapide');
						$this->assertRefused($this->replayQuick('doQuick', $eAsset, ['acquisitionVat' => '1']), $situation.' : l\'envoi du champ rapide');
						$this->assertEquals($acquisitionVat, AssetLib::getById($eAsset['id'])['acquisitionVat'], $situation.' : la réponse ne change pas');

					} else {
						$this->assertEquals([FALSE, ...$expected], $this->getQuestion($this->openQuick($eAsset)), $situation.' : au champ rapide');
					}

					if($isNotSubject) {
						$this->assertEquals('not-subject', $this->getStateAt($body, date('Y-m-d', strtotime($date.' + 1 day'))), $situation.' : à une autre date sans TVA');
						$this->assertEquals('asked', $this->getStateAt($body, '2000-01-01'), $situation.' : à une date non renseignée');
						$this->assertEquals('asked', $this->getStateAt($body, ''), $situation.' : sans date');
					}

					$this->assertEquals($acquisitionVat, $this->sendUpdate($eAsset, $this->getQuestion($body)[2], $accountingMode)['acquisitionVat'], $situation.' : ce que montre le formulaire s\'enregistre');

				}

			}

		});

	}

	/** Mis en service après une TVA déduite, un bien garde « Oui » à toute date et le choix de le changer. Après « Non », sa date le juge. */
	public function testAnAssetInProgressWithItsVatKeepsTheQuestion(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$regime = $this->setRegimeWithLabel(\financialYear\FinancialYear::ACCOUNTING, FALSE);

		foreach([TRUE, FALSE] as $answer) {

			$eAsset = $this->sendForm(['assetInProgress' => $this->createAssetInProgress($answer)['id']], \financialYear\FinancialYear::ACCOUNTING, $answer ? '1' : '0');
			$situation = $regime.', bien en cours à « '.($answer ? 'Oui' : 'Non').' »';
			$expected = $answer ? [FALSE, ['1', '0', ''], '1', TRUE, FALSE] : [FALSE, ['0'], '0', FALSE, TRUE];

			$this->assertEquals($answer, $eAsset['acquisitionVat'], $situation.' : la réponse');
			$this->assertEquals($expected, $this->getQuestion($this->openUpdateForm($eAsset)['body']), $situation.' : au formulaire');

			if($answer) {
				$this->assertEquals($expected, $this->getQuestion($this->openQuick($eAsset)), $situation.' : au champ rapide');
			} else {
				$this->assertRefused($this->replayQuick('quick', $eAsset, []), $situation.' : le champ rapide');
			}

		}

	}

	/** Les notes de l'origine conseillent de choisir « Oui » : elles ne se montrent qu'avec le choix, jamais sous un « Non » qui n'en laisse pas. */
	public function testTheNotesOfTheOriginComeWithTheChoice(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		// Redevable depuis l'ouverture, et non redevable avant : la date de la fiche peut passer de l'une à l'autre
		$regime = $this->setRegimeWithLabel(\financialYear\FinancialYear::ACCOUNTING, TRUE);
		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', FALSE, '2015-01-01');

		foreach([
			'achat sans TVA' => ['operation' => $this->createPurchase([[self::LABEL_TO, 1000.0, NULL]])['id']],
			'TVA non rattachée' => ['operation' => $this->createPurchase([[self::LABEL_TO, 1000.0, 200.0], [self::LABEL_FROM, 500.0, NULL]], isLinked: FALSE)['id']],
			'bien en cours à « Non »' => ['assetInProgress' => $this->createAssetInProgress(FALSE)['id']],
		] as $case => $origin) {

			$body = $this->openFormFrom($origin)['body'];
			$fields = $this->getFields($body);

			$this->assertEquals('not-subject', $this->getStateAt($body, '2016-01-01'), $regime.', '.$case.' : la date passe avant l\'assujettissement');
			$this->assertEquals([1, 0], [substr_count($fields['asked'] ?? '', 'Choisissez « Oui »'), substr_count($fields['not-subject'] ?? '', 'Choisissez')], $regime.', '.$case.' : la note');
			$this->assertEquals(['asked'], array_keys($this->getFields($this->removeTemplates($body))), $regime.', '.$case.' : un seul champ dans le formulaire');

		}

	}

	/**
	 * Le « Oui » que l'écriture d'achat établit suit la date : « Non » à une date sans TVA, comme il s'enregistre, et « Oui » à une date
	 * redevable, non renseignée ou effacée. Celui d'une immobilisation en cours, que sa date ne juge pas, reste à toute date.
	 */
	public function testAKnownAnswerFollowsTheDate(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		// Redevable depuis l'ouverture, non redevable à partir de 2015, non renseigné avant
		$regime = $this->setRegimeWithLabel(\financialYear\FinancialYear::ACCOUNTING, TRUE);
		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', FALSE, '2015-01-01');

		$openingDate = $this->eFinancialYear()['startDate'];

		foreach([$openingDate => ['known', TRUE], '2016-01-01' => ['not-subject', FALSE], '2014-01-01' => ['known', TRUE]] as $date => [$state, $expected]) {

			$origin = ['operation' => $this->createPurchase([[self::LABEL_TO, 1000.0, 200.0]])['id']];
			$body = $this->openFormFrom($origin)['body'];
			$situation = $regime.', achat à la TVA déduite, au '.$date;

			$this->assertEquals([$state, 'known'], [$this->getStateAt($body, $date), $this->getStateAt($body, '')], $situation.' : la réponse montrée, puis sans date');

			$shown = $this->getAttribute($this->getInputs($this->getFields($body)[$state], 'acquisitionVat')[0], 'value');

			$this->assertEquals($expected ? '1' : '0', $shown, $situation.' : la réponse envoyée');
			$this->assertEquals($expected, $this->sendForm($origin, \financialYear\FinancialYear::ACCOUNTING, $shown, $date)['acquisitionVat'], $situation.' : elle s\'enregistre');

		}

		$origin = ['assetInProgress' => $this->createAssetInProgress(TRUE)['id']];
		$body = $this->openFormFrom($origin)['body'];

		foreach([$openingDate, '2016-01-01', '2014-01-01', ''] as $date) {
			$this->assertEquals('known', $this->getStateAt($body, $date), $regime.', bien en cours à la TVA déduite, au « '.$date.' »');
		}

		$this->assertEquals(['known'], array_keys($this->getFields($body)), $regime.', bien en cours à la TVA déduite : « Oui » seul');

	}

	/** Une subvention saisie à la main reçoit la même question : son compte n'est pas connu quand le formulaire s'ouvre. */
	public function testAGrantTypedByHandIsAsked(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$regime = $this->setRegimeWithLabel(\financialYear\FinancialYear::ACCOUNTING, FALSE);
		$eAsset = $this->sendForm([], \financialYear\FinancialYear::ACCOUNTING, '0', accountLabel: self::LABEL_GRANT);

		$this->assertEquals([TRUE, FALSE], [$eAsset['isGrant'], $eAsset['acquisitionVat']], $regime.' : la subvention est à « Non »');
		$this->assertEquals([FALSE, ['0'], '0', FALSE, TRUE], $this->getQuestion($this->openUpdateForm($eAsset)['body']), $regime.' : « Non », sans choix');

	}

	/** Ce que montre la question : cachée ou non, les réponses proposées, celle qui s'envoie, l'aide sur la revente, la phrase d'une date sans TVA. */
	private function getQuestion(string $body): array {

		$body = $this->removeTemplates($body);
		$inputs = $this->getInputs($body, 'acquisitionVat');
		$sent = array_values(array_filter($inputs, fn(string $input) => str_contains($input, 'type="hidden"') or str_contains($input, 'checked')));

		$this->assertEquals(1, count($sent), 'une seule réponse s\'envoie');

		return [
			preg_match('/<div [^>]*class="[^"]*\bhide\b[^"]*"[^>]*data-acquisition-vat-states=/', $body) === 1,
			array_map(fn(string $input) => $this->getAttribute($input, 'value'), $inputs),
			$this->getAttribute($sent[0] ?? '', 'value'),
			str_contains($body, 'vous devrez la collecter si vous revendez l\'immobilisation.'),
			str_contains($body, 'À la date d\'acquisition de l\'immobilisation, votre structure n\'était pas redevable de la TVA.<'),
		];

	}

	/** L'état que le formulaire prendra à une date saisie, lu comme `Asset.toggleAcquisitionVat()`, et que la page doit avoir rendu. */
	private function getStateAt(string $body, string $date): string {

		$this->assertEquals(1, preg_match('/ data-acquisition-vat-states="([^"]*)"/', $body, $matches), 'la page pose les états');

		['withoutDate' => $withoutDate, 'stored' => $stored, 'periods' => $periods] = json_decode(html_entity_decode($matches[1]), TRUE);

		if($date === '') {
			$state = $withoutDate;
		} else if($stored !== NULL and $stored['date'] === $date) {
			$state = $stored['state'];
		} else {
			$state = array_last(array_filter($periods, fn(array $period) => $period['from'] === NULL or $period['from'] <= $date))['state'];
		}

		$this->assertTrue($state === 'hidden' or isset($this->getFields($body)[$state]), 'la page a rendu l\'état '.$state);

		return $state;

	}

	/** Le champ de chaque état rendu, celui du formulaire et ceux qui attendent. */
	private function getFields(string $body): array {

		preg_match_all('/<div data-acquisition-vat="([^"]*)">(.*?)(?=<div data-acquisition-vat="|<\/template>|$)/s', $body, $matches);

		$this->assertEquals($matches[1], array_unique($matches[1]), 'chaque état est rendu une fois');
		$this->assertEquals(max(0, count($matches[1]) - 1), substr_count($body, '<template><div data-acquisition-vat="'), 'un template par état qui attend');

		return array_combine($matches[1], $matches[2]);

	}

	private function removeTemplates(string $body): string {
		return preg_replace('/<template>.*?<\/template>/s', '', $body);
	}

	private function isQuestionHidden(string $body): bool {
		return $this->getQuestion($body)[0];
	}

	/** La fiche ouvre-t-elle le champ rapide de la réponse ? NULL quand elle ne la montre pas. */
	private function hasQuick(Asset $eAsset): ?bool {

		$data = new \stdClass();
		$this->replayOnFinancialYear('/immobilisation/{id}', 'GET', ['structure' => (string)static::STRUCTURE, 'id' => (string)$eAsset['id']], data: $data);

		$value = new \ReflectionMethod(AssetUi::class, 'getAcquisitionVat')->invoke(NULL, $data->e);

		return ($value === NULL) ? NULL : str_contains($value, 'acquisitionVat');

	}

	/** L'historique de la TVA commence un mois après l'ouverture : personne n'a dit si la structure était redevable avant. */
	private function startHistoryLater(bool $hasVat): void {

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();
		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', $hasVat, date('Y-m-d', strtotime($this->eFinancialYear()['startDate'].' + 1 month')));

	}

	/** Le champ rapide de la fiche, tel que la page le prépare et le rend. */
	private function openQuick(Asset $eAsset): string {

		$data = new \stdClass();
		$thrown = $this->replayQuick('quick', $eAsset, [], $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'le champ rapide s\'ouvre : '.$this->describeThrown($thrown));

		return new \util\FormUi()->quick($data->e, $data->property);

	}

	private function replayQuick(string $page, Asset $eAsset, array $input, ?\stdClass $data = NULL): \Throwable {

		return $this->replayOnFinancialYear(NULL, 'POST', [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$eAsset['id'],
			'property' => 'acquisitionVat',
		] + $input, data: $data, request: '@module/asset/Asset/'.$page);

	}

	private function assertRefused(\Throwable $thrown, string $situation): void {
		$this->assertTrue($thrown instanceof \NotExpectedAction, $situation.' est refusé : '.$this->describeThrown($thrown));
	}

	private function assertSaved(\Throwable $thrown): void {
		$this->assertTrue($thrown instanceof \ReloadAction, 'la page enregistre : '.$this->describeThrown($thrown));
	}

	/** L'historique de la TVA commence après l'écriture : personne ne sait si la structure était assujettie, la question se pose. */
	public function testAnUnknownLiabilityIsAsked(): void {

		if($this->prepareDecor() === FALSE) {
			return;
		}

		$this->eachLiableMode(function(string $accountingMode) {

			$regime = $this->setRegimeWithLabel($accountingMode, TRUE);

			$this->startHistoryLater(FALSE);

			$eAsset = $this->openForm($this->createPurchase([[self::LABEL_TO, 1000.0, NULL]]));

			$this->assertEquals([NULL, FALSE, TRUE], [$eAsset['hasVatAcquisition'], $eAsset['isAcquisitionVatKnown'], $eAsset['isPurchaseWithoutVat']], $regime.' : la question est posée, avec sa note');
			$this->assertEquals(TRUE, $this->createAssetFrom($this->createPurchase([[self::LABEL_TO, 1000.0, NULL]]), $accountingMode, '1')['acquisitionVat'], $regime.' : et la réponse est gardée');
			$this->assertEquals(TRUE, $this->openForm($this->createPurchase([[self::LABEL_TO, 1000.0, 200.0]]))['acquisitionVat'], $regime.' : la TVA de la pièce la prouve');

		});

	}

	private function prepareDecor(): bool {

		// La page refuse une acquisition future et ouvre l'exercice du jour
		$this->setClock(self::ENDED_DATE.' 12:00:00');

		return $this->requireDecor();

	}

	private function setRegimeWithLabel(string $accountingMode, bool $hasVat): string {

		$this->setRegime($this->eFinancialYear(), $accountingMode, $hasVat);

		return $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

	}

	/** Les deux tenues d'une structure assujettie : eachAccountingMode() refuse un cas qui lit l'assujettissement. */
	private function eachLiableMode(\Closure $scenario): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {
			$scenario($accountingMode);
		}

	}

	/** Un virement d'un compte d'immobilisation à un autre. Rend la ligne d'arrivée, celle qui attend la fiche. */
	private function createTransfer(string $labelFrom = self::LABEL_FROM): \journal\Operation {

		return $this->createEntry([
			[self::LABEL_TO, \journal\Operation::DEBIT, 1000.0],
			[$labelFrom, \journal\Operation::CREDIT, 1000.0],
		]);

	}

	/** Une subvention reçue en banque. Rend la ligne de la subvention, celle qui attend la fiche. */
	private function createAssetInProgress(?bool $answer): Asset {

		return self::asset($this->eFinancialYear(), [
			'accountNumber' => '231',
			'accountLabel' => self::LABEL_IN_PROGRESS,
			'description' => 'Serre en cours',
			'value' => 1000.0,
			'acquisitionVat' => $answer,
			'economicMode' => Asset::WITHOUT,
			'fiscalMode' => Asset::WITHOUT,
		]);

	}

	private function createGrant(): \journal\Operation {

		return $this->createEntry([
			[self::LABEL_GRANT, \journal\Operation::CREDIT, 1000.0],
			['51200000', \journal\Operation::DEBIT, 1000.0],
		]);

	}

	/**
	 * Une facture d'achat au fournisseur, une ligne par compte et montant, chacune avec sa TVA ou sans. Rend la première
	 * ligne. `$isLinked` à FALSE laisse la TVA sans ligne désignée, comme l'import d'un FEC.
	 */
	private function createPurchase(array $purchases, bool $isLinked = TRUE): \journal\Operation {

		$lines = [];
		$total = 0.0;

		foreach($purchases as [$accountLabel, $amount, $vat]) {

			$lines[] = [$accountLabel, \journal\Operation::DEBIT, $amount];
			$total += $amount;

			if($vat !== NULL) {
				$lines[] = ['44566000', \journal\Operation::DEBIT, $vat, $isLinked ? count($lines) - 1 : NULL];
				$total += $vat;
			}

		}

		$lines[] = ['40100000', \journal\Operation::CREDIT, $total];

		return $this->createEntry($lines);

	}

	/**
	 * Une pièce, une ligne par compte, sens et montant, et le rang de la ligne qu'une TVA désigne. Rend la première, relue
	 * comme la page la lit.
	 *
	 * Sans build() : createCollection() est le chemin des générateurs et des imports, et une pièce sans rattachement de
	 * TVA ne naît que là.
	 */
	private function createEntry(array $lines): \journal\Operation {

		$eFinancialYear = $this->eFinancialYear();
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$cOperation = new \Collection();

		foreach($lines as [$accountLabel, $type, $amount]) {

			$cOperation->append(new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'date' => $eFinancialYear['startDate'],
				'accountNumber' => rtrim($accountLabel, '0'),
				'accountLabel' => $accountLabel,
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
				'hash' => $hash,
				'description' => 'Achat du test',
				'type' => $type,
				'amount' => $amount,
			]));

		}

		\journal\OperationLib::createCollection($cOperation);

		$ids = \journal\Operation::model()
			->select(['id'])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getIds();

		$this->assertEquals(count($lines), count($ids), 'la pièce est écrite en entier');

		foreach($lines as $position => $line) {

			if(($line[3] ?? NULL) !== NULL) {
				// Sans OperationLib::update() : seule la ligne désignée est posée, comme la saisie l'écrit avec la TVA
				\journal\Operation::model()->update(new \journal\Operation(['id' => $ids[$position]]), ['operation' => new \journal\Operation(['id' => $ids[$line[3]]])]);
			}

		}

		return \journal\OperationLib::getByIdWithElements($ids[0]);

	}

	/** La fiche neuve telle que la page la prépare pour le formulaire. */
	private function openForm(\journal\Operation $eOperation): Asset {
		return $this->openFormFrom(['operation' => $eOperation['id']])['e'];
	}

	/** La page prépare la fiche, et le formulaire rendu pose la question de la TVA ou écrit la réponse, selon ce qu'elle en dit. */
	private function openFormFrom(array $origin): array {

		$data = new \stdClass();
		$thrown = $this->replayOnFinancialYear('create', 'GET', ['structure' => (string)static::STRUCTURE] + array_map(strval(...), $origin), data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'le formulaire s\'ouvre : '.$this->describeThrown($thrown));

		$body = $this->renderForm($data, $data->eOperation, $data->classPrefix);

		$inputs = $this->getInputs($body, 'acquisitionVat');
		$getValues = fn(array $inputs) => array_map(fn(string $input) => $this->getAttribute($input, 'value'), array_values($inputs));
		$value = array_search($data->e['acquisitionVat'], self::ANSWERS, TRUE);

		if($data->e['isAcquisitionVatKnown']) {
			$this->assertEquals([(string)$value], $getValues($inputs), 'le formulaire rendu écrit la réponse');
		} else if(($data->e['acquisitionDate'] ?? NULL) !== NULL and $data->e['hasVatAcquisition'] === FALSE and $this->eFinancialYear()->isCashReceipts() === FALSE) {
			$this->assertEquals(['0'], $getValues($inputs), 'le formulaire rendu écrit « Non » à une date sans TVA');
		} else {
			$this->assertEquals(['1', '0', ''], $getValues($inputs), 'le formulaire rendu pose la question de la TVA');
			$this->assertEquals([(string)$value], $getValues(array_filter($inputs, fn(string $input) => str_contains($input, 'checked'))), 'avec la réponse connue déjà choisie, « Je ne sais pas » sinon');
		}

		return ['e' => $data->e, 'body' => $body];

	}

	/** Le formulaire de modification d'une fiche, tel que la page le prépare et le rend. */
	private function openUpdateForm(Asset $eAsset): array {

		$data = new \stdClass();
		$thrown = $this->replayOnFinancialYear('update', 'GET', ['structure' => (string)static::STRUCTURE, 'id' => (string)$eAsset['id']], data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'la modification s\'ouvre : '.$this->describeThrown($thrown));

		return ['e' => $data->e, 'body' => $this->renderForm($data, new \journal\Operation(), '')];

	}

	private function renderForm(\stdClass $data, \journal\Operation $eOperation, string $classPrefix): string {

		// Le champ du compte lit la structure dans l'adresse de la page, que le rejeu referme
		$getInitial = $_GET;
		$_GET['structure'] = (string)static::STRUCTURE;

		try {

			return new RegisterUi()->createOrUpdate(
				$data->eStructure,
				$data->eStructure['cFinancialYear'],
				$data->e,
				$eOperation,
				$data->eAssetInProgress,
				$data->cAmortizationDuration,
				classPrefix: $classPrefix,
			)->body;

		} finally {
			$_GET = $getInitial;
		}

	}

	/** Le nombre de notes sous chacune des deux dates du formulaire, acquisition puis mise en service. */
	private function countDateNotes(\journal\Operation $eOperation): array {

		$body = $this->openFormFrom(['operation' => $eOperation['id']])['body'];

		return [$this->countNotes($body, 'acquisitionDate'), $this->countNotes($body, 'startDate')];

	}

	/** Le nombre de notes que le formulaire rendu met sous un champ, du début de son groupe à celui du suivant. */
	private function countNotes(string $body, string $property): int {

		$groups = array_values(array_filter(
			preg_split('/(?=<div [^>]*data-wrapper=")/', $this->removeTemplates($body)),
			fn(string $group) => preg_match('/^<div [^>]*data-wrapper="'.$property.'[ "*]/', $group) === 1,
		));

		$this->assertEquals(1, count($groups), 'le formulaire a un groupe pour '.$property);

		return preg_match_all('/class="form-info[ "]/', $groups[0]);

	}

	/** La valeur que le formulaire rendu envoie, et le nombre de champs où la saisir. */
	private function getFormValue(string $body): array {

		return [
			array_map(fn(string $input) => (float)$this->getAttribute($input, 'value'), $this->getInputs($body, 'value')),
			count($this->getInputs($body, 'value-calculation')),
		];

	}

	/** Ce que la page de la fiche dit de sa valeur : hors taxes, toutes taxes comprises, ou rien. */
	private function getValueExcludingVat(Asset $eAsset): ?bool {

		$data = new \stdClass();
		$thrown = $this->replayOnFinancialYear('/immobilisation/{id}', 'GET', ['structure' => (string)static::STRUCTURE, 'id' => (string)$eAsset['id']], data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'la fiche s\'ouvre : '.$this->describeThrown($thrown));

		return $data->e['isValueExcludingVat'];

	}

	/** Les dates d'acquisition et de mise en service que le formulaire rendu propose, vides quand il les demande. */
	private function getFormDates(\journal\Operation $eOperation): array {

		$body = $this->openFormFrom(['operation' => $eOperation['id']])['body'];

		return array_map(function(string $property) use($body) {

			$inputs = $this->getInputs($body, $property);

			$this->assertEquals(1, count($inputs), 'le formulaire a le champ '.$property);

			return $this->getAttribute($inputs[0], 'value');

		}, ['acquisitionDate', 'startDate']);

	}

	private function getInputs(string $body, string $name): array {

		preg_match_all('/<input [^>]*name="'.$name.'"[^>]*>/', $this->removeTemplates($body), $matches);

		return $matches[0];

	}

	private function getAttribute(string $input, string $attribute): string {
		return preg_match('/ '.$attribute.'="([^"]*)"/', $input, $matches) ? $matches[1] : '';
	}

	/** La fiche que l'envoi du formulaire a créée depuis l'écriture, relue en base. */
	private function createAssetFrom(\journal\Operation $eOperation, string $accountingMode, string $answer, ?string $date = NULL): Asset {
		return $this->sendForm(['operation' => $eOperation['id']], $accountingMode, $answer, $date);
	}

	private function getInput(string $accountingMode, string $answer, ?string $date = NULL, string $accountLabel = self::LABEL_TO): array {

		$date ??= $this->eFinancialYear()['startDate'];

		$input = [
			'structure' => (string)static::STRUCTURE,
			'description' => 'Bien du test',
			'accountNumber' => rtrim($accountLabel, '0'),
			'value' => '1000',
			'acquisitionDate' => $date,
			'acquisitionVat' => $answer,
			'startDate' => $date,
		];

		if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
			$input += [
				'accountLabel' => $accountLabel,
				'residualValue' => '0',
				'economicMode' => Asset::WITHOUT,
				'fiscalMode' => Asset::WITHOUT,
			];
		} else {
			$input += [
				'fiscalDuration' => '5',
				'fiscalDurationScale' => 'year',
			];
		}

		return $input;

	}

	private function sendForm(array $origin, string $accountingMode, string $answer, ?string $date = NULL, string $accountLabel = self::LABEL_TO): Asset {

		$idBefore = $this->getLastId();

		$thrown = $this->replayOnFinancialYear('doCreate', 'POST', array_map(strval(...), $origin) + $this->getInput($accountingMode, $answer, $date, $accountLabel));

		$this->assertTrue($thrown instanceof \ReloadAction, 'la fiche est créée : '.$this->describeThrown($thrown));

		$cAsset = Asset::model()
			->select(Asset::getSelection())
			->whereId('>', $idBefore)
			->getCollection();

		if($cAsset->count() !== 1) {
			throw new \Exception($cAsset->count().' fiche(s) créée(s) par l\'envoi au lieu d\'une');
		}

		return $cAsset->first();

	}

	/**
	 * La fiche que l'envoi de sa modification a enregistrée, relue en base. Les champs cachés sont ceux du formulaire rendu,
	 * qui désigne lui-même la fiche.
	 */
	private function sendUpdate(Asset $eAsset, string $answer, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING): Asset {

		preg_match_all('/<input [^>]*type="hidden"[^>]*>/', $this->removeTemplates($this->openUpdateForm($eAsset)['body']), $matches);

		$hidden = [];

		foreach($matches[0] as $input) {
			$hidden[$this->getAttribute($input, 'name')] = html_entity_decode($this->getAttribute($input, 'value'));
		}

		$thrown = $this->replayOnFinancialYear('doUpdate', 'POST', $this->getInput($accountingMode, $answer) + $hidden);

		$this->assertTrue($thrown instanceof \ReloadAction, 'la fiche est modifiée : '.$this->describeThrown($thrown));

		return AssetLib::getById($eAsset['id']);

	}

	/**
	 * La page de la fiche, sur l'exercice du décor, dont elle lit la tenue. L'exercice regardé est posé en mémoire : dans
	 * l'adresse, la page l'écrirait sur le compte du décor.
	 */
	private function replayOnFinancialYear(?string $name, string $method, array $input, ?\stdClass $data = NULL, string $request = 'asset/index'): \Throwable {

		$eUser = $this->getUser();

		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$viewsCachedInitial = $viewsCached->getValue();
		$viewsCached->setValue(NULL, ['structure-member-view-'.static::STRUCTURE.'-'.$eUser['id'] => ['viewAccountingYear' => $this->eFinancialYear()['id']]] + $viewsCachedInitial);

		try {
			return $this->replayPage($request, $name, $method, $eUser, $input, data: $data);
		} finally {
			$viewsCached->setValue(NULL, $viewsCachedInitial);
		}

	}

	private function getLastId(): int {

		return Asset::model()
			->select(['id'])
			->sort(['id' => SORT_DESC])
			->getCollection(0, 1)
			->getIds()[0] ?? 0;

	}

}
?>
