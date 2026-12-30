<?php
namespace journal;

/**
 * Rediriger vers le filtre « immobilisation sans fiche » seulement quand il sait retrouver l'écriture.
 *
 * Après une saisie, la page renvoie au livre journal avec needsAsset=1 pour que l'utilisateur crée
 * la fiche qui manque. Le filtre, lui, ne retient que les classes 2 et 13, hors amortissements et
 * immobilisations en cours (OperationLib::getWithoutAsset()).
 * Toute condition de redirection écrite séparément finit par en diverger : mesuré le 2026-09-08 sur
 * un achat au compte 60000000, que acceptAttachAsset() déclare rattachable au titre du rattrapage
 * « immobilisation passée en charge », et que le filtre ne peut pas contenir. L'écran affichait
 * « aucune écriture ne correspond » sur une modification qui venait de réussir.
 *
 * Le test porte donc sur l'accord des deux, pas sur une liste de comptes : ce que
 * containsWithoutAsset() annonce doit être exactement ce que le filtre affiche.
 *
 * Il fixe aussi le geste offert sur chaque écriture du filtre : créer la fiche au débit et pour une
 * subvention, seulement rattacher un avoir, sur un exercice ouvert comme sur un exercice clos.
 *
 * Il fixe enfin ce que le filtre tait : les achats qu'un virement a déplacés sur un autre compte d'immobilisation,
 * et ce virement. Une écriture validée ou déclarée en TVA, elle, y reste, puisqu'elle se rattache encore.
 *
 * Lancement : dev/test package=journal file=NeedsAssetRedirect
 */
class NeedsAssetRedirectTest extends \account\AccountingTest {

	/** Un compte d'immobilisation, celui que le filtre retient. */
	const ACCOUNT_ASSET = '215';
	const LABEL_ASSET = '21540000';

	/** Un compte d'achat : rattachable à une fiche par rattrapage, jamais affiché par le filtre. */
	const ACCOUNT_BUY = '601';
	const LABEL_BUY = '60110000';

	/** Une immobilisation en cours : classe 2, mais explicitement écartée du filtre. */
	const ACCOUNT_IN_PROGRESS = '231';
	const LABEL_IN_PROGRESS = '23100000';

	/** Une subvention d'investissement : reçue au crédit, sa fiche naît là. */
	const LABEL_GRANT = '13100000';

	/** Trois comptes que la structure de référence ne mouvemente pas : leur solde sans fiche est celui du test. */
	const LABEL_TRANSFER_FROM = '21399100';
	const LABEL_TRANSFER_TO = '21549100';
	const LABEL_TRANSFER_OTHER = '21829100';
	const LABELS_TRANSFER = [self::LABEL_TRANSFER_FROM, self::LABEL_TRANSFER_TO, self::LABEL_TRANSFER_OTHER];

	const DESCRIPTION = 'TEST écriture sans fiche';

	/** Une écriture d'immobilisation sans fiche : le cas pour lequel la redirection existe. */
	public function testAssetOperationIsAnnouncedAndFound(): void {

		$cOperation = $this->createOperation(self::ACCOUNT_ASSET, self::LABEL_ASSET);

		$this->assertEquals(TRUE, OperationLib::containsWithoutAsset($cOperation), 'la redirection annonce le filtre');
		$this->assertEquals(TRUE, $this->isFiltered($cOperation), 'et le filtre la contient');

	}

	/**
	 * Le cas du 2026-09-08 : l'achat que acceptAttachAsset() accepte au titre du rattrapage.
	 * Sans l'accord des deux, la modification redirigeait sur un filtre vide.
	 */
	public function testBuyOperationIsNeitherAnnouncedNorFound(): void {

		$cOperation = $this->createOperation(self::ACCOUNT_BUY, self::LABEL_BUY);

		$this->assertEquals(TRUE, $cOperation->first()->acceptAttachAsset(), 'un achat reste rattachable à une fiche');
		$this->assertEquals(FALSE, OperationLib::containsWithoutAsset($cOperation), 'mais la redirection ne l\'annonce pas');
		$this->assertEquals(FALSE, $this->isFiltered($cOperation), 'puisque le filtre ne la contient pas');

	}

	/** Une immobilisation en cours n'attend pas de fiche : les deux doivent la taire. */
	public function testInProgressOperationIsNeitherAnnouncedNorFound(): void {

		$cOperation = $this->createOperation(self::ACCOUNT_IN_PROGRESS, self::LABEL_IN_PROGRESS);

		$this->assertEquals(FALSE, OperationLib::containsWithoutAsset($cOperation), 'la redirection se tait');
		$this->assertEquals(FALSE, $this->isFiltered($cOperation), 'et le filtre aussi');

	}

	/** Le contrôle sait échouer : une écriture d'immobilisation existe bien dans l'exercice testé. */
	public function testTheFilterIsNotEmptyByAccident(): void {

		$cOperation = $this->createOperation(self::ACCOUNT_ASSET, self::LABEL_ASSET);

		$cOperationWithoutAsset = OperationLib::getWithoutAsset($this->eFinancialYear());

		$this->assertEquals(TRUE, $cOperationWithoutAsset->count() > 0, 'le filtre rend quelque chose');
		$this->assertEquals(FALSE, OperationLib::containsWithoutAsset(new \Collection()), 'et un groupe vide n\'annonce rien');

	}

	/**
	 * Un achat validé, ou figé par une déclaration de TVA, se rattache encore (`Operation::acceptAttachAssetState()`) :
	 * le taire laisserait le bien sans fiche ni dotation, sans rien qui le signale.
	 */
	public function testNumberedOperationStillAwaitsItsAsset(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eFinancialYear();
			$this->setRegime($eFinancialYear, $accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, self::LABEL_ASSET, Operation::DEBIT, number: 990001);

			$this->assertEquals(990001, $eOperation['number'], $accountingMode.' : l\'écriture est validée');
			$this->assertEquals(TRUE, $eOperation->acceptAttachAsset(), $accountingMode.' : elle se rattache');
			$this->assertEquals(TRUE, $this->isFiltered(new \Collection([$eOperation])), $accountingMode.' : le filtre la montre');
			$this->assertEquals(TRUE, OperationLib::containsWithoutAsset(new \Collection([$eOperation])), $accountingMode.' : et la redirection l\'annonce');

		});

	}

	/**
	 * Deux achats virés ensemble sur un autre compte d'immobilisation : le compte de départ est revenu à zéro, et c'est
	 * la ligne d'arrivée qui attend la fiche.
	 */
	public function testTransferredPurchasesNoLongerAwait(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$eOperationFirst = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 5076.57, 990001);
			$eOperationSecond = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 8333.33, 990002);

			$this->assertEquals([$eOperationFirst['id'], $eOperationSecond['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : avant le virement, les deux achats attendent');

			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 13409.90],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 13409.90],
			]);

			$this->assertEquals([$cOperation->last()['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : après, seule la ligne d\'arrivée attend');

		});

	}

	/** Un achat du même montant passé après le virement attend toujours sa fiche : le virement n'annule que ce qui le précède. */
	public function testPurchaseAfterTransferStillAwaits(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 860.0);
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 860.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 860.0],
			]);

			$eOperationAfter = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 860.0, day: 10);

			$this->assertEquals([$cOperation->last()['id'], $eOperationAfter['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : le second achat reste');

		});

	}

	/** Un virement qui ne prend qu'une part du compte ne dit pas laquelle : tout reste affiché, jusqu'au virement du reste. */
	public function testPartialTransferHidesNothing(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0);
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 999.99],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 999.99],
			]);

			$this->assertEquals([$eOperation['id'], $cOperation->first()['id'], $cOperation->last()['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : un centime d\'écart suffit');

			$cOperationRest = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 0.01],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 0.01],
			], day: 5);

			$this->assertEquals([$cOperation->last()['id'], $cOperationRest->last()['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : viré en deux fois, l\'achat est soldé');

		});

	}

	/**
	 * Deux biens de même valeur sur le même compte, celui de l'exercice précédent et celui de l'exercice en cours. Un
	 * virement de l'un des deux ramène à zéro les lignes de l'exercice, mais il a pu déplacer l'ancien ; un virement des
	 * deux ramène le compte à zéro, et l'ancien a déjà sa fiche. La réponse est la même avant et après l'ouverture, qui
	 * écrit l'à-nouveau souvent des mois après les premières saisies.
	 */
	public function testTransferOfAPreviousYearAssetHidesNoPurchase(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach([[FALSE, 3500.0], [TRUE, 3500.0], [FALSE, 7000.0], [TRUE, 7000.0]] as [$hasOpening, $amount]) {

				$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);
				$this->attach($this->createLine($this->getPreviousFinancialYear($eFinancialYear), self::LABEL_TRANSFER_FROM, Operation::DEBIT, 3500.0));

				if($hasOpening) {
					$this->createOpening($eFinancialYear, self::LABEL_TRANSFER_FROM, 3500.0);
				}

				$eOperation = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 3500.0, day: 5);
				$cOperation = $this->createEntry($eFinancialYear, [
					[self::LABEL_TRANSFER_FROM, Operation::CREDIT, $amount],
					[self::LABEL_TRANSFER_TO, Operation::DEBIT, $amount],
				], day: 10);

				$this->assertEquals(
					[$eOperation['id'], ...$cOperation->getIds()],
					$this->getTransferIds($eFinancialYear),
					$accountingMode.', à-nouveau '.($hasOpening ? 'écrit' : 'pas encore écrit').', virement de '.$amount.' : l\'achat attend toujours sa fiche'
				);

			}

		});

	}

	/**
	 * Un compte que l'exercice précédent a lui-même ramené à zéro n'y a rien laissé : l'achat viré cette année est soldé.
	 * Celui de l'exercice précédent l'est aussi, sans que l'achat suivant y compte.
	 */
	public function testAccountSettledThePreviousYearCarriesNothing(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);
			$transfer = [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 700.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 700.0],
			];

			$eFinancialYearPrevious = $this->getPreviousFinancialYear($eFinancialYear);
			$this->createLine($eFinancialYearPrevious, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 700.0);
			$cOperationPrevious = $this->createEntry($eFinancialYearPrevious, $transfer, day: 5);

			$this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 700.0);
			$cOperation = $this->createEntry($eFinancialYear, $transfer, day: 5);
			$eOperationAfter = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0, day: 10);

			$this->assertEquals([$cOperation->last()['id'], $eOperationAfter['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : l\'achat viré est soldé');
			$this->assertEquals([$cOperationPrevious->last()['id']], $this->getTransferIds($eFinancialYearPrevious), $accountingMode.' : celui de l\'exercice précédent aussi');

		});

	}

	/**
	 * L'ancien bien viré seul libère le compte, à-nouveau écrit ou non : l'achat qui suit, viré à son tour, est soldé.
	 */
	public function testPurchaseAfterThePreviousAssetLeftIsSettled(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach([FALSE, TRUE] as $hasOpening) {

				$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);
				$this->attach($this->createLine($this->getPreviousFinancialYear($eFinancialYear), self::LABEL_TRANSFER_FROM, Operation::DEBIT, 700.0));

				if($hasOpening) {
					$this->createOpening($eFinancialYear, self::LABEL_TRANSFER_FROM, 700.0);
				}

				$cOperationAsset = $this->createEntry($eFinancialYear, [
					[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 700.0],
					[self::LABEL_TRANSFER_TO, Operation::DEBIT, 700.0],
				], day: 5);

				$this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0, day: 10);
				$cOperation = $this->createEntry($eFinancialYear, [
					[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
					[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
				], day: 15);

				$this->assertEquals(
					[...$cOperationAsset->getIds(), $cOperation->last()['id']],
					$this->getTransferIds($eFinancialYear),
					$accountingMode.', à-nouveau '.($hasOpening ? 'écrit' : 'pas encore écrit').' : seul le second virement est soldé'
				);

			}

		});

	}

	/**
	 * L'à-nouveau de l'exercice précédent reprend déjà la valeur de celui d'avant : elle ne compte pas deux fois, et la
	 * sortie du bien laisse le compte à zéro.
	 */
	public function testPreviousOpeningIsNotCountedTwice(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);
			$eFinancialYearPrevious = $this->getPreviousFinancialYear($eFinancialYear);

			$this->createLine($this->getPreviousFinancialYear($eFinancialYearPrevious), self::LABEL_TRANSFER_FROM, Operation::DEBIT, 700.0);
			$this->createOpening($eFinancialYearPrevious, self::LABEL_TRANSFER_FROM, 700.0);
			$this->createLine($eFinancialYearPrevious, self::LABEL_TRANSFER_FROM, Operation::CREDIT, 700.0, day: 5);

			$this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0);
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			], day: 5);

			$this->assertEquals([$cOperation->last()['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : l\'achat viré est soldé');

		});

	}

	/**
	 * Un virement défait par l'écriture inverse : l'achat et le virement sont soldés, et la valeur revenue sur le compte
	 * de départ attend sa fiche sur la ligne qui l'y ramène.
	 */
	public function testReversedTransferAwaitsOnTheReturnLine(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0);
			$this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			], day: 5);
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::CREDIT, 1000.0],
			], day: 10);

			$this->assertEquals([$cOperation->first()['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : seule la ligne de retour reste');

		});

	}

	/**
	 * Deux comptes virés le même jour : l'un revient à zéro, l'autre reçoit un virement plus grand que ses achats, qui
	 * déplace donc aussi une valeur que l'exercice n'explique pas. Le premier est soldé, le second reste affiché.
	 */
	public function testEachAccountIsSettledAlone(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0);
			$eOperationOther = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_OTHER, Operation::DEBIT, 500.0);

			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			]);
			$cOperationOther = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_OTHER, Operation::CREDIT, 600.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 600.0],
			]);

			$this->assertEquals(
				[$eOperationOther['id'], $cOperation->last()['id'], $cOperationOther->first()['id'], $cOperationOther->last()['id']],
				$this->getTransferIds($eFinancialYear),
				$accountingMode.' : le compte soldé seul disparaît'
			);

		});

	}

	/**
	 * Un bien acheté puis vendu dans l'exercice, sans fiche : le compte revient aussi à zéro, mais l'achat attend sa
	 * fiche, et la fiche sa sortie.
	 */
	public function testSoldPurchaseStillAwaits(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1522.0);

			foreach([
				'par la valeur comptable' => [[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1522.0], ['65700000', Operation::DEBIT, 1243.81], ['28139910', Operation::DEBIT, 278.19]],
				'par un amortissement seul' => [[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1522.0], ['28139910', Operation::DEBIT, 1522.0]],
				'par la banque' => [[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1522.0], ['51200000', Operation::DEBIT, 1522.0]],
				'sans contrepartie' => [[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1522.0]],
			] as $case => $lines) {

				$cOperation = $this->createEntry($eFinancialYear, $lines);

				$this->assertEquals([$eOperation['id'], $cOperation->first()['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : sorti '.$case.', l\'achat reste');

				// Sans OperationLib::delete() : seul le compte doit revenir à l'état d'avant la sortie, d'un cas au suivant
				Operation::model()->whereHash($cOperation->first()['hash'])->delete();

			}

		});

	}

	/**
	 * Un bien vendu et un autre viré, sur le même compte : les deux crédits soldent le compte à eux deux, mais la vente
	 * n'est pas un virement. Le bien vendu attend toujours sa fiche, et tout reste affiché.
	 */
	public function testSaleBesideATransferSettlesNothing(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$eOperationSold = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1522.0);
			$eOperationMoved = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 860.0);

			$cOperationSale = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1522.0],
				['51200000', Operation::DEBIT, 1522.0],
			]);
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 860.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 860.0],
			]);

			$this->assertEquals(
				[$eOperationSold['id'], $eOperationMoved['id'], $cOperationSale->first()['id'], $cOperation->first()['id'], $cOperation->last()['id']],
				$this->getTransferIds($eFinancialYear),
				$accountingMode.' : une vente ne solde rien'
			);

		});

	}

	/** Un achat de la veille et un achat du jour même, du même montant : rien ne dit lequel le virement déplace, les deux restent. */
	public function testPurchaseOnTheTransferDayStillAwaits(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$eOperationBefore = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 860.0);
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 860.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 860.0],
			], day: 1);
			$eOperationSameDay = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 860.0, day: 1);

			$this->assertEquals(
				[$eOperationBefore['id'], $cOperation->first()['id'], $cOperation->last()['id'], $eOperationSameDay['id']],
				$this->getTransferIds($eFinancialYear),
				$accountingMode.' : tout reste affiché'
			);

		});

	}

	/**
	 * Un virement qui déplace un bien d'un exercice précédent, puis un achat du même montant : le compte est revenu à zéro
	 * avant l'achat, qui n'a rien à voir avec ce virement.
	 */
	public function testTransferOfACarriedAssetHidesNoLaterPurchase(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$this->createEntry($eFinancialYear, [[self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0]], letter: JournalSetting::HASH_LETTER_RETAINED);
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			], day: 5);
			$eOperationAfter = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0, day: 10);

			$this->assertEquals([...$cOperation->getIds(), $eOperationAfter['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : l\'achat d\'après reste');

		});

	}

	/**
	 * Le même virement quand l'exercice ne porte pas le bien d'avant : le compte passe créditeur, et ni un achat ni deux
	 * ne comblent ce manque. Un virement suivant solde encore les achats qui le précèdent.
	 */
	public function testTransferOfAnUnknownAssetHidesNoLaterPurchase(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			]);
			$eOperationFirst = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 400.0, day: 5);
			$eOperationSecond = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 600.0, day: 10);

			$ids = $cOperation->getIds();

			$this->assertEquals([...$ids, $eOperationFirst['id'], $eOperationSecond['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : les deux achats restent');

			$cOperationNext = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			], day: 15);

			$this->assertEquals([...$ids, $cOperationNext->last()['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : virés à leur tour, ils sont soldés');

		});

	}

	/**
	 * Deux biens jumeaux sur un même compte, le premier avec sa fiche, et un virement qui n'en déplace qu'un : le compte
	 * porte encore l'autre, donc rien n'est soldé. Le premier sorti par une vente rattachée, l'autre ne l'est pas non plus.
	 */
	public function testTwinWithoutAssetStillAwaits(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$this->attach($this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0));
			$eOperationTwin = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0, day: 5);
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			], day: 10);

			$this->assertEquals([$eOperationTwin['id'], ...$cOperation->getIds()], $this->getTransferIds($eFinancialYear), $accountingMode.' : le jumeau sans fiche reste');

			$eOperationOther = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_OTHER, Operation::DEBIT, 700.0);
			$this->attach($this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_OTHER, Operation::CREDIT, 700.0],
				['51200000', Operation::DEBIT, 700.0],
			], day: 5)->first());
			$eOperationMoved = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_OTHER, Operation::DEBIT, 300.0, day: 10);
			$cOperationOther = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_OTHER, Operation::CREDIT, 300.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 300.0],
			], day: 15);

			$ids = $this->getTransferIds($eFinancialYear);

			$this->assertTrue(in_array($eOperationOther['id'], $ids), $accountingMode.' : l\'achat d\'avant la vente rattachée reste');
			$this->assertFalse(in_array($eOperationMoved['id'], $ids), $accountingMode.' : celui que le virement déplace est soldé');
			$this->assertTrue(in_array($cOperationOther->last()['id'], $ids), $accountingMode.' : et sa ligne d\'arrivée attend');

		});

	}

	/**
	 * Un achat dont une partie a déjà sa fiche, puis un virement de tout le compte : rien ne dit si le virement a déplacé
	 * la part qui a sa fiche, et tout reste affiché. Un virement rattaché lui-même en partie ne solde rien non plus.
	 */
	public function testPartlyAttachedPurchaseStillAwaits(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0);
			$this->attach($eOperation, 400.0);
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			], day: 10);

			$this->assertEquals([$eOperation['id'], ...$cOperation->getIds()], $this->getTransferIds($eFinancialYear), $accountingMode.' : l\'achat rattaché en partie reste');

			$eOperationOther = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_OTHER, Operation::DEBIT, 700.0);
			$cOperationOther = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_OTHER, Operation::CREDIT, 700.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 700.0],
			], day: 10);

			$this->assertFalse(in_array($eOperationOther['id'], $this->getTransferIds($eFinancialYear)), $accountingMode.' : un virement sans rattachement solde l\'achat');

			$this->attach($cOperationOther->first(), 200.0);

			$this->assertTrue(in_array($eOperationOther['id'], $this->getTransferIds($eFinancialYear)), $accountingMode.' : rattaché en partie, il ne le solde plus');

		});

	}

	/**
	 * Un à-nouveau saisi à la main, au premier jour et dans un journal de bilan, porte un bien des exercices précédents
	 * que rien ne rattache à sa fiche : le virement de tout le compte ne solde donc rien. La même ligne saisie dans un
	 * autre journal est un achat de l'exercice. Le livre des recettes n'a pas de journal de bilan.
	 */
	public function testTypedOpeningSettlesNothing(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$journals = [JournalSetting::JOURNAL_CODE_OD => FALSE];

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				$journals[JournalSetting::JOURNAL_CODE_OD_BILAN] = TRUE;
			}

			foreach($journals as $journal => $isOpening) {

				$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

				$cOperationFirst = $this->createEntry($eFinancialYear, [[self::LABEL_TRANSFER_FROM, Operation::DEBIT, 3500.0]], journal: $journal);
				$eOperation = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 3500.0, day: 5);
				$cOperation = $this->createEntry($eFinancialYear, [
					[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 7000.0],
					[self::LABEL_TRANSFER_TO, Operation::DEBIT, 7000.0],
				], day: 10);

				$this->assertEquals(
					$isOpening ? [...$cOperationFirst->getIds(), $eOperation['id'], ...$cOperation->getIds()] : [$cOperation->last()['id']],
					$this->getTransferIds($eFinancialYear),
					$accountingMode.', journal '.$journal.' : '.($isOpening ? 'l\'à-nouveau saisi laisse tout affiché' : 'l\'achat du premier jour est soldé avec l\'autre')
				);

			}

		});

	}

	/**
	 * Un bien d'un exercice précédent viré, et un achat sans fiche sorti le même jour par une vente déjà rattachée à sa
	 * fiche : le virement ramène le compte à zéro, mais il n'a pas déplacé cet achat, qui reste à rattacher.
	 */
	public function testAttachedSaleBesideACarriedAssetSettlesNothing(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$this->createEntry($eFinancialYear, [[self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0]], letter: JournalSetting::HASH_LETTER_RETAINED);
			$eOperation = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 700.0, day: 5);
			$this->attach($this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 700.0],
				['51200000', Operation::DEBIT, 700.0],
			], day: 5)->first());
			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			], day: 5);

			$this->assertEquals([$eOperation['id'], ...$cOperation->getIds()], $this->getTransferIds($eFinancialYear), $accountingMode.' : tout reste affiché');

		});

	}

	/** Un achat viré en immobilisation en cours n'attend plus rien ici : la liste ne suit pas les immobilisations en cours. */
	public function testPurchaseMovedToInProgressNoLongerAwaits(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 1000.0);
			$this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 1000.0],
				[self::LABEL_IN_PROGRESS, Operation::DEBIT, 1000.0],
			]);

			$this->assertEquals([], $this->getTransferIds($eFinancialYear), $accountingMode.' : en cours, il n\'attend pas de fiche');

			$cOperation = $this->createEntry($eFinancialYear, [
				[self::LABEL_IN_PROGRESS, Operation::CREDIT, 1000.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 1000.0],
			], day: 5);

			$this->assertEquals([$cOperation->last()['id']], $this->getTransferIds($eFinancialYear), $accountingMode.' : mis en service, il l\'attend');

		});

	}

	/** Une facture due que la clôture a écrite ne se rattache pas : elle n'est pas listée, son règlement le sera. */
	public function testClosingEntryIsNeitherAnnouncedNorFound(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$cOperation = $this->createEntry($eFinancialYear, [[self::LABEL_TRANSFER_TO, Operation::DEBIT, 10000.0]], 990003, letter: JournalSetting::HASH_LETTER_ACCRUAL);

			$this->assertFalse($cOperation->first()->acceptAttachAssetState(), $accountingMode.' : l\'écriture de la clôture ne se rattache pas');
			$this->assertEquals([], $this->getTransferIds($eFinancialYear), $accountingMode.' : elle n\'est donc pas listée');

		});

	}

	/** La synthèse d'un mois tait l'achat viré le mois suivant : le virement se cherche sur l'exercice, pas sur le mois. */
	public function testMonthIgnoresPurchaseTransferredLater(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eTransferFinancialYear($accountingMode, $hasVat);

			$from = $eFinancialYear['startDate'];
			$to = date('Y-m-t', strtotime($from));

			$eOperation = $this->createLine($eFinancialYear, self::LABEL_TRANSFER_FROM, Operation::DEBIT, 860.0);

			$this->assertEquals(TRUE, in_array($eOperation['id'], OperationLib::getWithoutAssetByMonth($eFinancialYear, $from, $to)->getIds()), $accountingMode.' : avant le virement, le mois montre l\'achat');

			$this->createEntry($eFinancialYear, [
				[self::LABEL_TRANSFER_FROM, Operation::CREDIT, 860.0],
				[self::LABEL_TRANSFER_TO, Operation::DEBIT, 860.0],
			], day: 40);

			$this->assertEquals(FALSE, in_array($eOperation['id'], OperationLib::getWithoutAssetByMonth($eFinancialYear, $from, $to)->getIds()), $accountingMode.' : après, il ne le montre plus');

		});

	}

	/**
	 * Un avoir d'immobilisation ne fait pas naître de fiche : il baisse la valeur de celle qui existe déjà,
	 * en s'y rattachant. Créer depuis lui ferait naître une fiche d'un montant positif pris en valeur absolue.
	 */
	public function testAssetCreditOnlyAttaches(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eFinancialYear();
			$this->setRegime($eFinancialYear, $accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, self::LABEL_ASSET, Operation::CREDIT);

			$this->assertEquals(FALSE, $eOperation->acceptCreateAsset(), $accountingMode.' : un avoir ne crée pas de fiche');
			$this->assertEquals(TRUE, $eOperation->acceptAttachAsset(), $accountingMode.' : il se rattache à la fiche existante');

		});

	}

	/** Le contrôle du précédent sait passer : au débit, l'écriture d'immobilisation porte l'acquisition. */
	public function testAssetDebitCreates(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eFinancialYear();
			$this->setRegime($eFinancialYear, $accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, self::LABEL_ASSET, Operation::DEBIT);

			$this->assertEquals(TRUE, $eOperation->acceptCreateAsset(), $accountingMode.' : une acquisition crée sa fiche');

		});

	}

	/**
	 * La subvention d'investissement se reçoit au crédit, et sa fiche naît là. En recettes-dépenses,
	 * aucune subvention ne se rattache à une fiche (acceptAssetLink()) : le refus vient alors du régime.
	 */
	public function testGrantCreditCreates(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->eFinancialYear();
			$this->setRegime($eFinancialYear, $accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, self::LABEL_GRANT, Operation::CREDIT);

			$expected = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => TRUE,
				\financialYear\FinancialYear::CASH_RECEIPTS => FALSE,
			};

			$this->assertEquals($expected, $eOperation->acceptCreateAsset(), $accountingMode.' : une subvention reçue au crédit');

		});

	}

	/**
	 * Une structure qui découvre l'année suivante un bien acheté sans fiche le rattrape depuis l'écriture
	 * de l'exercice clos : ni la création ni le rattachement ne regardent la clôture. Mesuré le 2026-10-22
	 * sur le parc de dev, neuf rattachements posés ainsi après la clôture (sur deux structures).
	 */
	public function testClosedFinancialYearStillCreatesAndAttaches(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$eFinancialYear = $this->findFinancialYearByYear('2025');

			$this->assertEquals(TRUE, $eFinancialYear->isClosed(), 'l\'exercice testé est clos');

			$this->setRegime($eFinancialYear, $accountingMode, $hasVat);

			$eOperation = $this->createLine($eFinancialYear, self::LABEL_ASSET, Operation::DEBIT);

			$this->assertEquals(TRUE, $eOperation->acceptCreateAsset(), $accountingMode.' : la fiche se crée depuis un exercice clos');
			$this->assertEquals(TRUE, $eOperation->acceptAttachAsset(), $accountingMode.' : et l\'écriture s\'y rattache');
			$this->assertTrue(in_array($eOperation['id'], OperationLib::getWithoutAsset($eFinancialYear)->getIds()), $accountingMode.' : elle attend donc sa fiche');

		});

	}

	/**
	 * Ce que le livre journal affiche réellement sous needsAsset=1, interrogé par le même chemin que
	 * l'écran : applySearch(), et non une requête réécrite pour le test.
	 */
	private function isFiltered(\Collection $cOperation): bool {

		$search = new \Search([
			'financialYear' => $this->eFinancialYear(),
			'needsAsset' => 1
		]);

		$operationIds = OperationLib::applySearch($search)
			->select(['id'])
			->getCollection()
			->getIds();

		return $cOperation->contains(fn($eOperation) => in_array($eOperation['id'], $operationIds));

	}

	private function eFinancialYear(): \financialYear\FinancialYear {

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ouvert courant sur la structure de référence #'.static::STRUCTURE);
		}

		return $eFinancialYear;

	}

	/** Une écriture posée par le chemin du formulaire, celui qui mène aux redirections testées. */
	private function createOperation(string $accountNumber, string $accountLabel): \Collection {

		$eFinancialYear = $this->eFinancialYear();

		if(\account\AccountLib::askByClass($accountNumber, $eFinancialYear)->empty()) {
			throw new \Exception('Compte '.$accountNumber.' absent du plan de la structure de référence #'.static::STRUCTURE);
		}

		$_POST['journalCode'] = JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_OD)['id'];

		$cOperation = OperationLib::prepareOperations(\structure\Structure::getConnected(), [
			'financialYear' => $eFinancialYear['id'],
			'date' => [0 => $eFinancialYear['startDate']],
			'accountNumber' => [0 => $accountNumber],
			'accountLabel' => [0 => $accountLabel],
			'description' => [0 => 'TEST redirection needsAsset'],
			'document' => [0 => ''],
			'thirdParty' => [0 => ''],
			'type' => [0 => Operation::DEBIT],
			'amount' => [0 => 100.00],
			'vatRate' => [0 => 0.0],
			'vatValue' => [0 => 0.0],
		]);

		if($cOperation->empty()) {
			throw new \Exception('La saisie de référence a échoué sur le compte '.$accountNumber);
		}

		return OperationLib::getByHash($cOperation->first()['hash']);

	}

	/** L'exercice ouvert, sous le régime voulu, ses comptes de virement vidés de ce qu'un passage précédent y a posé. */
	private function eTransferFinancialYear(string $accountingMode, bool $hasVat): \financialYear\FinancialYear {

		$eFinancialYear = $this->eFinancialYear();
		$this->setRegime($eFinancialYear, $accountingMode, $hasVat);

		// Sans OperationLib::delete() : ces comptes ne portent que les lignes de ce test, sans pièce ni banque à défaire
		Operation::model()
			->whereAccountLabel('IN', self::LABELS_TRANSFER)
			->whereDescription(self::DESCRIPTION)
			->delete();

		$this->assertDecorPresent(
			Operation::model()->whereAccountLabel('IN', self::LABELS_TRANSFER)->exists() === FALSE,
			'les comptes de virement du test ne portent aucune autre écriture'
		);

		return $eFinancialYear;

	}

	private function getPreviousFinancialYear(\financialYear\FinancialYear $eFinancialYear): \financialYear\FinancialYear {

		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);
		$this->assertDecorPresent($eFinancialYearPrevious->notEmpty(), 'la structure de référence a deux exercices avant celui en cours');

		return $eFinancialYearPrevious;

	}

	/** L'à-nouveau d'un compte, tel que l'ouverture de l'exercice le pose à son premier jour. */
	private function createOpening(\financialYear\FinancialYear $eFinancialYear, string $accountLabel, float $amount): void {

		$eOperation = $this->createEntry($eFinancialYear, [[$accountLabel, Operation::DEBIT, $amount]], letter: JournalSetting::HASH_LETTER_RETAINED)->first();

		// Sans OperationLib::update() : seule l'ouverture de l'exercice pose cette marque, que rien ne modifie ensuite
		Operation::model()->update($eOperation, ['isOpening' => TRUE]);

	}

	/** Les écritures des comptes de virement que le filtre montre, dans l'ordre de leur création. */
	private function getTransferIds(\financialYear\FinancialYear $eFinancialYear): array {

		$ids = OperationLib::getWithoutAsset($eFinancialYear)
			->find(fn($eOperation) => in_array($eOperation['accountLabel'], self::LABELS_TRANSFER))
			->getIds();

		sort($ids);

		return $ids;

	}

	/**
	 * Une écriture seule, au sens voulu et sur l'exercice voulu, relue comme l'écran la lit.
	 *
	 * Sans build() ni OperationLib::create() : tous deux refusent l'exercice clos que le test éprouve, alors que
	 * l'écriture testée est celle qu'on y a saisie avant la clôture. createCollection() est le chemin des
	 * générateurs et des imports, qui ne repose pas l'état de l'exercice ; il garde le contrôle de la date.
	 */
	private function createLine(\financialYear\FinancialYear $eFinancialYear, string $accountLabel, string $type, float $amount = 100.0, ?int $number = NULL, int $day = 0): Operation {

		return $this->createEntry($eFinancialYear, [[$accountLabel, $type, $amount]], $number, $day)->first();

	}

	/** Une pièce, une ligne par compte, sens et montant, datée de tant de jours après l'ouverture de l'exercice. */
	private function createEntry(\financialYear\FinancialYear $eFinancialYear, array $lines, ?int $number = NULL, int $day = 0, string $letter = JournalSetting::HASH_LETTER_WRITE, string $journal = JournalSetting::JOURNAL_CODE_OD): \Collection {

		$hash = OperationLib::generateHash($letter);
		$cOperation = new \Collection();

		foreach($lines as [$accountLabel, $type, $amount]) {

			$cOperation->append(new Operation([
				'financialYear' => $eFinancialYear,
				'date' => date('Y-m-d', strtotime($eFinancialYear['startDate'].' + '.$day.' days')),
				'accountNumber' => mb_substr($accountLabel, 0, 3),
				'accountLabel' => $accountLabel,
				'journalCode' => JournalCodeLib::askByCode($journal),
				'hash' => $hash,
				'description' => self::DESCRIPTION,
				'type' => $type,
				'amount' => $amount,
				'number' => $number,
			]));

		}

		OperationLib::createCollection($cOperation);

		return OperationLib::getByHash($hash);

	}

	/** L'écriture rattachée à une fiche, pour tout son montant ou pour la part donnée. */
	private function attach(Operation $eOperation, ?float $amount = NULL): void {

		$date = $eOperation['date'];
		$amount ??= $eOperation['amount'];

		// Sans build() ni AssetLib::create() : la fiche n'est là que pour porter le lien, et son plan ne compte pas
		$eAsset = new \asset\Asset([
			'accountNumber' => $eOperation['accountNumber'],
			'accountLabel' => $eOperation['accountLabel'],
			'value' => $amount,
			'residualValue' => 0.0,
			'description' => 'TEST fiche '.uniqid(),
			'economicMode' => \asset\Asset::LINEAR,
			'economicDuration' => 48,
			'fiscalMode' => \asset\Asset::LINEAR,
			'fiscalDuration' => 48,
			'isExcess' => FALSE,
			'excessAmortization' => 0.0,
			'excessRecovery' => 0.0,
			'economicAmortization' => 0.0,
			'isGrant' => FALSE,
			'acquisitionVat' => TRUE,
			'acquisitionDate' => $date,
			'startDate' => $date,
			'endDate' => date('Y-m-d', strtotime($date.' + 48 month - 1 day')),
			'status' => \asset\Asset::ONGOING,
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]);

		\asset\Asset::model()->insert($eAsset);

		// Sans AssetLib::attach() : il refuse la vente d'une fiche qui n'est pas sortie, et seul le montant rattaché compte ici
		$eOperationAsset = new OperationAsset([
			'operation' => $eOperation,
			'asset' => $eAsset,
			'amount' => $amount,
			'mode' => OperationAsset::MATCH,
		]);

		OperationAsset::model()->insert($eOperationAsset);

	}

	private function setRegime(\financialYear\FinancialYear $eFinancialYear, string $accountingMode, bool $hasVat): void {

		// Portés sur l'élément avant l'écriture : update($e, $values) écrit la base et laisse l'élément tel quel
		$eFinancialYear['accountingMode'] = $accountingMode;
		$eFinancialYear['accountingType'] = match($accountingMode) {
			\financialYear\FinancialYear::ACCOUNTING => \financialYear\FinancialYear::ACCRUAL,
			\financialYear\FinancialYear::CASH_RECEIPTS => \financialYear\FinancialYear::CASH,
		};

		// Sans build() : l'écran de l'exercice refuse de changer la tenue d'un exercice qui porte des écritures, ou qui est clos
		\financialYear\FinancialYear::model()->update($eFinancialYear, $eFinancialYear->extracts(['accountingMode', 'accountingType']));

		// Sans ConfigurationLib : la TVA se pose ici pour la matrice des régimes, pas comme un choix de la structure
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

}
