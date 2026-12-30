<?php
namespace proof;

/**
 * Le montant se corrige depuis la fiche, par la saisie rapide. Sur une nature sans TVA (`Proof::getPropertiesOutsideNature()`),
 * seuls le montant et la devise changent ; sur les autres, le montant se corrige avec sa TVA. Le versé d'un relevé de
 * versements et le net payé d'un bulletin de paie restent tant que le montant corrigé les couvre.
 *
 * Lancement : dev/test package=proof file=AmountQuick
 */
class AmountQuickTest extends ProofFixtureTest {

	const VAT = [['rate' => 20.0, 'base' => 100.0, 'amount' => 20.0]];

	public function setUp(): void {

		parent::setUp();

		$this->connectAuthor();

	}

	/**
	 * Chaque nature qui a un montant et pas de TVA, avec la TVA et l'autoliquidation d'une lecture précédente en base : le
	 * montant s'enregistre, et elles restent telles quelles, que le formulaire poste des champs de TVA ou non.
	 */
	public function testNatureWithoutVat(): void {

		$natures = $this->getNatures(hasVat: FALSE);

		$this->assertTrue($natures !== [], 'contrôle du décor : des natures ont un montant sans TVA');

		foreach($natures as $nature) {

			foreach([
				'sans champ de TVA' => [],
				'avec une TVA postée' => ['vatAutoLiquidation' => '0', 'vatByRate' => [['rate' => '10', 'amount' => '5']]],
			] as $case => $inputVat) {

				$label = $nature.', '.$case;
				$eProof = $this->createProof($nature);

				$this->assertEquals([], $this->getFails($this->amountQuick($eProof, ['amount' => '150.5', 'currency' => 'CHF'] + $inputVat)), $label.' : la correction est acceptée');

				$eProofNew = $this->reload($eProof);

				$this->assertEquals([150.5, 'CHF'], [$eProofNew['amount'], $eProofNew['currency']], $label.' : le montant et la devise s\'enregistrent');
				$this->assertEquals([20.0, 100.0, 20.0], [(float)$eProofNew['vatByRate'][0]['rate'], (float)$eProofNew['vatByRate'][0]['base'], (float)$eProofNew['vatByRate'][0]['amount']], $label.' : la TVA en base reste');
				$this->assertTrue($eProofNew['vatAutoLiquidation'], $label.' : l\'autoliquidation en base reste');
				$this->assertFalse($eProofNew['edited']->value(Proof::VAT), $label.' : la TVA n\'est pas marquée corrigée');
				$this->assertTrue($eProofNew['edited']->value(Proof::AMOUNT), $label.' : le montant est marqué corrigé');

			}

		}

	}

	public function testRefusedAmountKeepsItsMessage(): void {

		foreach($this->getNatures(hasVat: FALSE) as $nature) {

			$eProof = $this->createProof($nature);

			$this->assertEquals(['Proof::amount.sign'], $this->getFails($this->amountQuick($eProof, ['amount' => '-150', 'currency' => 'EUR'])), $nature.' : un montant négatif est refusé pour son signe');
			$this->assertEquals(['Proof::amount.check'], $this->getFails($this->amountQuick($eProof, ['amount' => 'abc', 'currency' => 'EUR'])), $nature.' : un montant illisible est refusé');
			$this->assertEquals(120.0, $this->reload($eProof)['amount'], $nature.' : rien ne s\'écrit');

		}

	}

	/** Une nature à TVA construit toujours le montant et sa TVA ensemble. */
	public function testNatureWithVat(): void {

		foreach($this->getNatures(hasVat: TRUE) as $nature) {

			$sign = Proof::getNatureSign($nature);
			$eProof = $this->createProof($nature);

			$input = ['amount' => (string)(150 * $sign), 'currency' => 'EUR', 'vatAutoLiquidation' => '0'];

			$this->assertEquals(['Proof::vatByRate.vatOverAmount'], $this->getFails($this->amountQuick($eProof, $input + ['vatByRate' => [['rate' => '20', 'amount' => (string)(160 * $sign)]]])), $nature.' : une TVA plus forte que le montant est refusée');
			$this->assertEquals([], $this->getFails($this->amountQuick($eProof, $input + ['vatByRate' => [['rate' => '20', 'amount' => (string)(25 * $sign)]]])), $nature.' : le montant et sa TVA sont acceptés');

			$eProof = $this->reload($eProof);

			$this->assertEquals([150.0 * $sign, 25.0 * $sign, FALSE], [$eProof['amount'], (float)$eProof['vatByRate'][0]['amount'], $eProof['vatAutoLiquidation']], $nature.' : les trois s\'enregistrent');

		}

	}

	/** Le versé et le net payé restent sous un montant qui les couvre encore, et se vident sous un montant plus petit. */
	public function testPaidAmountKept(): void {

		foreach($this->getNaturesPaid() as $nature) {

			foreach([
				'plus grand que la somme payée' => ['110', 100.0],
				'égal à la somme payée' => ['100', 100.0],
				'plus petit que la somme payée' => ['99.99', NULL],
				// Un relevé ou un bulletin sans montant garde sa somme payée (lot versements-sans-montant)
				'vidé' => ['', 100.0],
			] as $case => [$amount, $expected]) {

				$eProof = $this->createProof($nature, amountDueForPayment: 100.0);

				$this->assertEquals([], $this->getFails($this->amountQuick($eProof, ['amount' => $amount, 'currency' => 'EUR'])), $nature.', montant '.$case.' : la correction est acceptée');

				$eProof = $this->reload($eProof);

				$this->assertTrue($eProof['amount'] === (($amount === '') ? NULL : (float)$amount), $nature.', montant '.$case.' : le montant s\'enregistre');
				$this->assertTrue($eProof['amountDueForPayment'] === $expected, $nature.', montant '.$case.' : la somme payée '.(($expected === NULL) ? 'se vide' : 'reste'));

			}

		}

	}

	/** « Corriger » poste la somme payée avec le montant : c'est elle qui s'enregistre, vidée comprise. */
	public function testPaidAmountPosted(): void {

		foreach($this->getNaturesPaid() as $nature) {

			foreach(['105' => 105.0, '' => NULL] as $posted => $expected) {

				$eProof = $this->createProof($nature, amountDueForPayment: 100.0);

				$this->runPage('doComplete', 'POST', [
					'id' => (string)$eProof['id'],
					'origin' => 'proof',
					'amount' => '110',
					'currency' => 'EUR',
					'amountDueForPayment' => (string)$posted,
					'filled' => ['amount', 'amountDueForPayment'],
				], 'proof/proof');

				$eProof = $this->reload($eProof);

				$this->assertEquals(110.0, $eProof['amount'], $nature.' : le montant s\'enregistre');
				$this->assertTrue($eProof['amountDueForPayment'] === $expected, $nature.' : la somme payée est celle qui est postée, « '.$posted.' »');

			}

		}

	}

	/** Le reste à régler de toute autre nature se vide, même sous un montant qui le couvre. */
	public function testAmountDueEmptied(): void {

		foreach(array_diff([...$this->getNatures(hasVat: TRUE), ...$this->getNatures(hasVat: FALSE)], $this->getNaturesPaid()) as $nature) {

			$sign = Proof::getNatureSign($nature);
			$eProof = $this->createProof($nature, amountDueForPayment: 50.0 * $sign);

			$this->assertEquals([], $this->getFails($this->amountQuick($eProof, ['amount' => (string)(150 * $sign), 'currency' => 'EUR', 'vatAutoLiquidation' => '0', 'vatByRate' => [['rate' => '20', 'amount' => (string)(25 * $sign)]]])), $nature.' : la correction est acceptée');
			$this->assertTrue($this->reload($eProof)['amountDueForPayment'] === NULL, $nature.' : le reste à régler se vide');

		}

	}

	/** Les champs que le formulaire poste, et le libellé du montant, qui n'est TTC que s'il a une TVA. */
	public function testForm(): void {

		foreach(Proof::model()->getPropertyEnum('nature') as $nature) {

			$eProof = $this->reload($this->createProof($nature));

			if($eProof->hasNatureProperty('amount') === FALSE) {
				continue;
			}

			$hasVat = $eProof->hasNatureProperty('vatByRate');

			$this->assertEquals(s("Montant TTC"), ProofUi::getPropertyLabel('amount', $eProof), $nature.' : hors de la saisie rapide, le libellé ne change pas');

			$eProof->setQuick(TRUE);
			$form = new \util\FormUi()->quick($eProof, 'amount');

			$this->assertTrue(str_contains($form, 'name="amount"') and str_contains($form, 'name="currency"'), $nature.' : le montant et la devise se postent');
			$this->assertEquals([$hasVat, $hasVat], [str_contains($form, 'vatByRate['), str_contains($form, 'name="vatAutoLiquidation"')], $nature.' : la TVA et l\'autoliquidation se postent '.($hasVat ? 'aussi' : 'pas'));
			$this->assertEquals($hasVat ? s("Montant TTC") : s("Montant"), ProofUi::getPropertyLabel('amount', $eProof), $nature.' : le libellé du montant');

		}

		// Le journal des actions ne connaît que l'identifiant du justificatif (`\securing\LogUi`)
		$this->assertEquals(s("Montant TTC"), ProofUi::getPropertyLabel('amount', new Proof(['id' => 1])), 'sans la nature, le libellé se lit');

	}

	private function getNaturesPaid(): array {
		return array_values(array_filter(Proof::model()->getPropertyEnum('nature'), Proof::hasPaidAmountNature(...)));
	}

	private function getNatures(bool $hasVat): array {

		return array_values(array_filter(
			Proof::model()->getPropertyEnum('nature'),
			function(string $nature) use($hasVat): bool {

				$eProof = new Proof(['nature' => $nature]);

				return ($eProof->hasNatureProperty('amount') and $eProof->hasNatureProperty('vatByRate') === $hasVat);

			}
		));

	}

	private function createProof(string $nature, ?float $amountDueForPayment = NULL): Proof {

		$eProof = $this->depositOk();

		// Ce que la lecture pose sous une nature puis garde quand la nature change : aucun formulaire ne poste cette TVA
		// sous une nature qui n'en a pas, `build()` la refuserait
		$sign = Proof::getNatureSign($nature);

		$eProof['nature'] = $nature;
		$eProof['amount'] = 120.0 * $sign;
		$eProof['currency'] = 'EUR';
		$eProof['vatByRate'] = Proof::getVatByRateSigned(self::VAT, $sign);
		$eProof['vatAutoLiquidation'] = TRUE;
		$eProof['amountDueForPayment'] = $amountDueForPayment;
		ProofLib::update($eProof, ['nature', 'amount', 'currency', 'vatByRate', 'vatAutoLiquidation', 'amountDueForPayment']);

		return $eProof;

	}

	private function amountQuick(Proof $eProof, array $input): \Action {
		return $this->runPage('/@module/proof/Proof/doQuick', 'POST', ['id' => (string)$eProof['id'], 'property' => 'amount'] + $input, 'proof/proof');
	}

	/** Les refus que la page rend, aucun quand elle recharge la fiche. */
	private function getFails(\Action $action): array {

		if($action instanceof \ReloadLayerAction) {
			return [];
		}

		if($action instanceof \FailAction === FALSE) {
			return [get_class($action)];
		}

		return array_map(fn(array $fail) => preg_replace('/^.*\\\\/', '', $fail[1]), new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->get());

	}

}
