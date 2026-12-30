<?php
namespace financialYear;

/**
 * Ce que l'ouverture à l'engagement extourne d'une clôture en trésorerie, quand plusieurs pièces y ont le même numéro : celle
 * qui attend sa facture (408, 4181) ou reprend un acompte (4191), jamais la facture reçue ou établie, qui se règle à son
 * compte de tiers (`OpeningLib::getAccrualManualIds()`). La règle est éprouvée sans base.
 *
 * L'ouverture elle-même est jouée par `OpeningAccrualEntry`, le règlement et la clôture qui suivent par
 * `vat/test/SettlementFlip.t.php`.
 *
 * Lancement : dev/test package=financialYear file=OpeningAccrualEntryRule
 */
class OpeningAccrualEntryRuleTest extends \Test {

	// Une ligne : son compte et son montant, débit positif
	const RECEIVED = [['601', 100.0], ['44586', 20.0], ['401', -120.0]];
	const AWAITED = [['602', 50.0], ['44586', 5.0], ['408', -55.0]];

	/**
	 * Les écritures de chaque cas dans l'ordre de leur enregistrement, puis le rang de celles que l'ouverture extourne.
	 *
	 * @return array<string, array{list<list<array{string, float}>>, list<int>}>
	 */
	public static function getCases(): array {

		return [
			'la facture avant' => [[self::RECEIVED, self::AWAITED], [1]],
			'la facture après' => [[self::AWAITED, self::RECEIVED], [0]],
			'la pièce attendue entre deux factures' => [[self::RECEIVED, self::AWAITED, self::RECEIVED], [1]],
			'deux pièces attendues' => [[self::AWAITED, self::RECEIVED, self::AWAITED], [0, 2]],
			'deux comptes et deux taxes sur la pièce attendue' => [[self::RECEIVED, [['602', 50.0], ['6226', 30.0], ['44586', 5.0], ['44589', 6.0], ['408', -91.0]]], [1]],
			'deux comptes et deux taxes sur la facture' => [[[['601', 50.0], ['6226', 50.0], ['44586', 10.0], ['44589', 5.0], ['401', -115.0]], self::AWAITED], [1]],
			'une immobilisation' => [[self::AWAITED, [['2154', 100.0], ['44586', 20.0], ['404', -120.0]]], [0]],
			'un avoir du fournisseur' => [[[['601', -100.0], ['44586', -20.0], ['401', 120.0]], self::AWAITED], [1]],
			'un avoir attendu' => [[self::RECEIVED, [['602', -50.0], ['44586', -5.0], ['408', 55.0]]], [1]],
			'un client, la vente facturée avant' => [[[['411', 120.0], ['701', -100.0], ['44587', -20.0]], [['4181', 55.0], ['701', -50.0], ['44587', -5.0]]], [1]],
			'un client, la vente facturée après' => [[[['4181', 55.0], ['701', -50.0], ['44587', -5.0]], [['411', 120.0], ['701', -100.0], ['44587', -20.0]]], [0]],
			'les acomptes repris d\'une souscription' => [[[['411', 120.0], ['701', -100.0], ['44587', -20.0]], [['4191', 40.0], ['701', -40.0]]], [1]],
			'le 408 en première ligne' => [[self::RECEIVED, [['408', -55.0], ['602', 50.0], ['44586', 5.0]]], [1]],
			'le 408 entre deux lignes' => [[self::RECEIVED, [['602', 50.0], ['408', -55.0], ['44586', 5.0]]], [1]],
			'sans TVA' => [[[['601', 120.0], ['401', -120.0]], [['602', 55.0], ['408', -55.0]]], [1]],
			'des centimes' => [[[['601', 0.1], ['602', 0.2], ['401', -0.3]], [['602', 0.7], ['6226', 0.1], ['408', -0.8]]], [1]],
			// Une remise du montant d'un autre compte : l'écriture s'équilibre avant sa contrepartie
			'une facture à zéro avant sa dernière ligne' => [[self::AWAITED, [['601', 30.0], ['6226', -30.0], ['602', 10.0], ['401', -10.0]]], [0]],
			'une pièce attendue à zéro avant sa dernière ligne' => [[self::RECEIVED, [['601', 30.0], ['6226', -30.0], ['602', 10.0], ['408', -10.0]]], [1]],
			// Un dépôt de déclaration écrit la part déduite après la dette (ClosingAccrualLib::writeDeducted())
			'une part de taxe écrite après la facture' => [[self::AWAITED, [['601', 100.0], ['401', -120.0], ['44585', 20.0]]], [0]],
			// Dans le doute, tout le numéro s'extourne
			'le 408 et le 401 dans une seule écriture' => [[[['601', 175.0], ['401', -120.0], ['408', -55.0]]], [0]],
			'une part de taxe qui équilibre la pièce attendue' => [[[['601', 100.0], ['401', -115.0]], [['602', 15.0], ['408', -15.0]], [['44585', 15.0]]], [0, 1, 2]],
			'une facture seule' => [[self::RECEIVED], []],
			'une pièce attendue seule' => [[self::AWAITED], [0]],
		];

	}

	public function testEachEntryIsReadAlone(): void {

		foreach(self::getCases() as $case => [$entries, $positions]) {

			$expected = [];
			$id = 1;

			foreach($entries as $position => $entry) {

				$ids = range($id, $id + count($entry) - 1);
				$id += count($entry);

				if(in_array($position, $positions, TRUE)) {
					array_push($expected, ...$ids);
				}

			}

			$this->assertIds($expected, $this->getOperations($entries), $case);

		}

	}

	/** L'ordre est celui de l'enregistrement, pas celui de la liste reçue. */
	public function testLinesAreReadInTheirOrder(): void {

		$operations = $this->getOperations([self::RECEIVED, self::AWAITED]);

		// 601, 602, 44586 (20), 44586 (5), 401, 408
		$shuffled = [$operations[0], $operations[3], $operations[1], $operations[4], $operations[2], $operations[5]];

		$this->assertIds([4, 5, 6], $shuffled, 'les trois lignes de la pièce attendue');

	}

	/** Deux clôtures ne se mêlent pas : la première laisse une pièce déséquilibrée, la seconde se lit sans elle. */
	public function testGroupsAreReadApart(): void {

		$operations = [
			...$this->getOperations([[['602', 50.0], ['408', -55.0]]], hash: 'premier'),
			...$this->getOperations([self::RECEIVED, self::AWAITED], hash: 'second', id: 3),
		];

		$this->assertIds([1, 2, 6, 7, 8], $operations, 'la première entière, la pièce attendue de la seconde');

	}

	/** Des lignes qui ne s'équilibrent jamais ne disent pas où finit une écriture : tout le numéro s'extourne. */
	public function testUnbalancedNumberIsReversedWhole(): void {

		$this->assertIds([1, 2, 3, 4, 5], $this->getOperations([self::RECEIVED, [['602', 50.0], ['408', -55.0]]]), 'la pièce attendue déséquilibrée');
		$this->assertIds([1, 2, 3, 4, 5], $this->getOperations([[['601', 100.0], ['401', -120.0]], self::AWAITED]), 'la facture déséquilibrée');
		$this->assertIds([1, 2, 3, 4, 5, 6, 7], $this->getOperations([self::AWAITED, self::RECEIVED, [['601', 1.0]]]), 'une ligne de trop à la fin');
		$this->assertIds([], $this->getOperations([[['601', 100.0], ['401', -120.0]]]), 'une facture déséquilibrée, sans pièce attendue');

	}

	/** Une ligne d'un autre groupe que celui des créances et des dettes n'est pas lue. */
	public function testOtherGroupsAreLeft(): void {
		$this->assertIds([], $this->getOperations([self::AWAITED], hash: 'autre', letter: \journal\JournalSetting::HASH_LETTER_WRITE), 'une écriture saisie au journal');
	}

	/** @param list<int> $expected */
	private function assertIds(array $expected, array $operations, string $label): void {

		$ids = OpeningLib::getAccrualManualIds(new \Collection($operations));
		sort($ids);

		$this->assertEquals($expected, $ids, $label);

	}

	/** Les lignes de ces écritures sous un même numéro, sans base : la règle ne lit que ces propriétés. */
	private function getOperations(array $entries, string $hash = 'groupe', int $id = 1, string $letter = \journal\JournalSetting::HASH_LETTER_ACCRUAL): array {

		$operations = [];

		foreach(array_merge(...$entries) as [$class, $amount]) {
			$operations[] = new \journal\Operation([
				'id' => $id++,
				'hash' => $hash.$letter,
				'document' => 'A',
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'type' => ($amount > 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
				'amount' => abs($amount),
			]);
		}

		return $operations;

	}

}
?>
