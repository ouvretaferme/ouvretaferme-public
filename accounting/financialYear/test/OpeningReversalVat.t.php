<?php
namespace financialYear;

/**
 * La TVA des extournes que l'ouverture écrit (`OpeningReversalLib`), lue dans les cases de la première déclaration de
 * 2027 sur la CA3, le 3517-S et le 3517-AGR. Le décor est celui de `OpeningReversalFixtureTest` ; les réponses de l'écran
 * d'ouverture sont jouées par `OpeningReversalAnswerTest`.
 *
 * L'extourne et la facture qui la remplace se compensent, et l'extourne seule reprend la taxe. La TVA d'un achat ne se
 * déduit qu'une fois, au titre du mois où le droit à déduction a pris naissance (CGI, art. 271, I, 3, encore applicable en
 * 2027 ; CIBS, art. L224-2).
 *
 * Lancement : dev/test package=financialYear file=OpeningReversalVat
 */
class OpeningReversalVatTest extends OpeningReversalFixtureTest {

	public function testSaleIsTakenBackUntilItsInvoice(): void {

		$this->eachForm(function(string $cerfa) {

			$this->reverse(fn() => $this->writeSale(self::DECEMBER, 100.0));

			$this->assertVat(-20.0, $cerfa, 'vente extournée seule');

			if($cerfa === \vat\Declaration::CA3) {
				$this->assertField(100.0, '0036', $cerfa, 'la base extournée est en ligne des sommes à déduire');
			}

			$this->writeSale(self::JANUARY, 100.0);
			$this->assertVat(0.0, $cerfa, 'vente extournée, puis sa facture définitive');

			$this->writeSale(self::JANUARY, 500.0);
			$this->assertVat(100.0, $cerfa, 'et 500 HT vendus en plus');

		});

	}

	public function testSaleReducesTheSalesOfThePeriod(): void {

		$this->eachForm(function(string $cerfa) {

			$this->reverse(fn() => $this->writeSale(self::DECEMBER, 100.0));
			$this->writeSale(self::JANUARY, 500.0);

			$this->assertField(400.0, '0207-base', $cerfa, 'base au taux normal');
			$this->assertField(80.0, '0207', $cerfa, 'taxe au taux normal');

		});

	}

	public function testPurchaseIsTakenBackUntilItsInvoice(): void {

		$this->eachForm(function(string $cerfa) {

			$this->reverse(fn() => $this->writePurchase(self::DECEMBER, 100.0));

			$this->writePurchase(self::JANUARY, 500.0);
			$this->assertVat(-80.0, $cerfa, 'achat extourné et 500 HT achetés');

			$this->writePurchase(self::JANUARY, 100.0);
			$this->assertVat(-100.0, $cerfa, 'et la facture définitive de l\'achat');

		});

	}

	/** Déclarée ou rectifiée en 2026, la pièce s'extourne dans les mêmes cases : 2027 seul décide de la suite. */
	public function testDeclaredPieceIsReversedInTheNewYear(): void {

		foreach(['déposée' => FALSE, 'rectifiée' => TRUE] as $label => $isRectified) {

			$this->eachForm(function(string $cerfa) use($label, $isRectified) {

				$this->reverse(fn() => $this->writeSale(self::DECEMBER, 100.0), fn(string $hash) => $this->declareEntry($hash, $isRectified));

				foreach($this->getReversals() as $eOperation) {
					$this->assertTrue($eOperation['vatDeclaration']->empty(), $cerfa.', vente '.$label.' : l\'extourne n\'est dans aucune déclaration');
					$this->assertEquals(NULL, $eOperation['vatRectifiedAt'], $cerfa.', vente '.$label.' : l\'extourne n\'est pas rectifiée');
				}

				$this->assertVat(-20.0, $cerfa, 'vente '.$label.', extournée seule');

				$this->writeSale(self::JANUARY, 100.0);
				$this->assertVat(0.0, $cerfa, 'vente '.$label.', extournée, puis sa facture');

			});

		}

	}

	/** Plusieurs taux, un arrondi, et la taxe avant sa base comme dans certains FEC. */
	public function testEachTaxFollowsItsOwnBase(): void {

		$this->eachForm(function(string $cerfa) {

			$this->reverse(function() {

				$hash = $this->write(self::DECEMBER, [
					['7011', -100.0, ['vatRate' => 20.0]],
					['44571', -20.0, ['base' => 0]],
					['7011', -33.33, ['vatRate' => 5.5]],
					// 1,83 au taux : la pièce a arrondi sa taxe autrement
					['44571', -1.84, ['base' => 2]],
					['411', 155.17],
				]);

				$this->write(self::DECEMBER, [
					['44571', -10.0],
					['7011', -100.0, ['vatRate' => 10.0]],
					['411', 110.0],
				]);

				$this->linkTaxBeforeItsBase();

				return $hash;

			});

			$cOperation = $this->getReversals();
			$bases = [];

			foreach($cOperation->find(fn($eOperation) => $eOperation['accountLabel'] === '44571000') as $eOperation) {

				$eOperationBase = $cOperation->find(fn($eOperationBase) => $eOperation['operation']->notEmpty() and $eOperationBase->is($eOperation['operation']))->first();

				$bases[] = [$eOperation['amount'], $eOperationBase['amount'] ?? NULL, $eOperationBase['vatRate'] ?? NULL];

			}

			$this->assertEquals([[1.84, 33.33, 5.5], [10.0, 100.0, 10.0], [20.0, 100.0, 20.0]], self::sort($bases), $cerfa.' : chaque taxe est reliée à l\'extourne de sa base');
			$this->assertVat(-31.84, $cerfa, 'trois taux et un arrondi', tolerance: 0.01);

		});

	}

	/** Due et déduite dans la même pièce : l'extourne rend l'une et l'autre. */
	public function testReverseChargeStaysAtZero(): void {

		$this->eachForm(function(string $cerfa) {

			$this->reverse(fn() => $this->write(self::DECEMBER, [
				['6011', 100.0, ['vatRate' => 20.0, 'vatRule' => \journal\Operation::VAT_AUTO_LIQUIDATION]],
				['445662', 20.0, ['base' => 0, 'vatRule' => \journal\Operation::VAT_AUTO_LIQUIDATION]],
				['4452', -20.0, ['base' => 0, 'vatRule' => \journal\Operation::VAT_AUTO_LIQUIDATION]],
				['401', -100.0],
			]));

			$cOperation = $this->getReversals();
			$idBase = $cOperation->find(fn($eOperation) => $eOperation['vatRate'] > 0.0)->first()['id'];

			$this->assertEquals([$idBase, $idBase], $cOperation->find(fn($eOperation) => str_starts_with($eOperation['accountLabel'], '445'))->makeArray(fn($eOperation) => $eOperation['operation']['id'] ?? NULL), $cerfa.' : la taxe due et la taxe déduite suivent la même base');

			$this->write(self::JANUARY, [
				['6011', 100.0, ['vatRate' => 20.0, 'vatRule' => \journal\Operation::VAT_AUTO_LIQUIDATION]],
				['445662', 20.0, ['base' => 0, 'vatRule' => \journal\Operation::VAT_AUTO_LIQUIDATION]],
				['4452', -20.0, ['base' => 0, 'vatRule' => \journal\Operation::VAT_AUTO_LIQUIDATION]],
				['401', -100.0],
			]);

			$this->assertVat(0.0, $cerfa, 'autoliquidation extournée, puis sa facture');

		});

	}

	/** Un journal décoché n'est pas extourné : la taxe restée dans l'autre journal ne se relie jamais à l'exercice clos. */
	public function testTaxWithoutItsReversedBaseHasNoLink(): void {

		$this->eachForm(function(string $cerfa) {

			$this->reverse(
				// Une vente et sa taxe à cheval sur deux journaux ne viennent que d'un import, chaque journal équilibré
				fn() => $this->write(self::DECEMBER, [
					['7011', -100.0, ['vatRate' => 20.0]],
					['411', 100.0],
					['44571', -20.0, ['base' => 0]],
					['411', 20.0],
				]),
				function() {

					// Sans build() : le journal ne sert qu'à rester décoché
					$eJournalCodeLeft = new \journal\JournalCode(['code' => 'EX2', 'name' => 'Extourne écartée', 'isReversable' => TRUE]);
					\journal\JournalCodeLib::create($eJournalCodeLeft);
					\journal\Operation::model()->whereJournalCode($this->eJournalCode)->whereAmount(100.0)->update(['journalCode' => $eJournalCodeLeft]);

				}
			);

			$cOperation = $this->getReversals();

			$this->assertEquals(['41100000', '44571000'], $cOperation->getColumn('accountLabel') |> array_values(...) |> self::sort(...), $cerfa.' : la taxe et le client, sans la vente du journal décoché');
			$this->assertTrue($cOperation->find(fn($eOperation) => $eOperation['operation']->notEmpty())->empty(), $cerfa.' : aucun lien');

		});

	}

	/** Le 44552 extourné n'est ni déclaré ni rectifié ; il n'a pas de base à suivre. */
	public function testVatToReverseIsReversedWithoutDeclaration(): void {

		$this->eachForm(function(string $cerfa) {

			$this->reverse(fn() => $this->write(self::DECEMBER, [['6011', 20.0], ['44552', -20.0]]), fn(string $hash) => $this->declareEntry($hash));

			$eOperation = $this->getReversals()->find(fn($eOperation) => $eOperation['accountLabel'] === '44552000')->first();

			$this->assertEquals([\journal\Operation::DEBIT, 20.0], [$eOperation['type'], $eOperation['amount']], $cerfa.' : le 44552 est extourné au débit');
			$this->assertTrue($eOperation['vatDeclaration']->empty(), $cerfa.' : dans aucune déclaration');

		});

	}

	/** Les quatre régimes : un livre des recettes n'a rien à extourner, une structure non assujettie n'a rien à déclarer. */
	public function testRegimes(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.' / '.($hasVat ? 'assujettie' : 'non assujettie');
			$types = ($accountingMode === FinancialYear::ACCOUNTING) ? [FinancialYear::ACCRUAL, FinancialYear::CASH] : [FinancialYear::CASH];

			foreach($types as $accountingType) {

				$this->restart($accountingMode, $hasVat, \vat\Declaration::CA12A, $accountingType);

				if($accountingMode === FinancialYear::CASH_RECEIPTS) {

					$this->createReversableJournal();
					$this->writeSale(self::DECEMBER, 100.0);
					$this->moveToReversableJournal();

					$eFinancialYearNext = $this->createNext();
					$this->closeFinancialYear();

					$this->assertFalse(FinancialYearLib::getById($eFinancialYearNext['id'])->acceptOpen(), $regime.' : un livre ne s\'ouvre pas');
					continue;

				}

				$this->reverse($hasVat ?
					fn() => $this->writeSale(self::DECEMBER, 100.0) :
					fn() => $this->write(self::DECEMBER, [['7011', -100.0], ['411', 100.0]])
				);

				$cOperation = $this->getReversals();

				$this->assertEquals($hasVat ? 3 : 2, $cOperation->count(), $regime.' '.$accountingType.' : lignes extournées');
				$this->assertEquals($hasVat ? 1 : 0, $cOperation->find(fn($eOperation) => $eOperation['operation']->notEmpty())->count(), $regime.' '.$accountingType.' : lignes reliées');

				if($hasVat) {
					$this->assertVat(-20.0, \vat\Declaration::CA12A, $regime.' '.$accountingType);
				}

			}

		});

	}

	/** La lettre, le règlement et la validation appartiennent à l'exercice clos ; le tiers, le compte et le taux suivent. */
	public function testLetteringStaysInTheClosedYear(): void {

		$this->eachForm(function(string $cerfa) {

			$this->reverse(fn() => $this->writeSale(self::DECEMBER, 100.0), function(string $hash) {

				$hashPayment = $this->write(self::DECEMBER, [['512', 120.0], ['411', -120.0]]);

				// Sans le Lib : une facture lettrée avec son règlement, comme un import la pose
				\journal\Operation::model()
					->whereHash('IN', [$hash, $hashPayment])
					->whereAccountLabel('LIKE', '411%')
					->update(['lettering' => 'AAA', 'letteredAt' => self::DECEMBER]);

			});

			$this->assertEquals(3, $this->getReversals()->count(), $cerfa.' : la vente est extournée, sans son règlement');

			foreach($this->getReversals() as $eOperation) {
				$this->assertEquals([NULL, NULL], [$eOperation['lettering'], $eOperation['letteredAt']], $cerfa.', '.$eOperation['accountLabel'].' : l\'extourne n\'est pas lettrée');
			}

			$this->assertEquals(2, \journal\Operation::model()->whereFinancialYear($this->eFinancialYearPrevious)->whereLettering('AAA')->count(), $cerfa.' : la vente et son règlement gardent leur lettre en 2026');

		});

	}

}
