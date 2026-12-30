<?php
namespace proof;

/**
 * Un groupe que la clôture constate ou que l'ouverture extourne réunit plusieurs pièces : le seul tiers
 * que ses écritures nomment n'est pas celui d'un justificatif sans fournisseur qu'on y rattache depuis sa
 * fiche. L'écriture saisie, qui ne tient qu'une pièce, donne toujours le sien (R-61). La règle vaut sous les
 * quatre régimes.
 *
 * Le rattachement que la clôture fait elle-même est éprouvé par
 * `ClosingAccrualProof::testWrittenLeavesTheProofWithoutThirdParty()`.
 *
 * Lancement : dev/test package=proof file=ThirdPartyClosing
 */
class ThirdPartyClosingTest extends ProofFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->connectAuthor();

	}

	public function testClosingGroupsNameNoThirdParty(): void {

		$accrual = \journal\JournalSetting::HASH_LETTER_ACCRUAL;

		$cases = [
			'une écriture saisie' => [\journal\JournalSetting::HASH_LETTER_WRITE, TRUE],
			'les dettes et créances constatées à la clôture' => [$accrual, FALSE],
			'leur extourne à l\'ouverture' => [$accrual.\journal\JournalSetting::HASH_LETTER_RETAINED, FALSE],
			'les charges et produits constatés d\'avance' => [\journal\JournalSetting::HASH_LETTER_DEFERRAL, FALSE],
		];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($cases): void {

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			foreach($cases as $case => [$letter, $isFilled]) {

				$label = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie').', '.$case;

				$eThirdParty = $this->createThirdPartyByName('Fournisseur du groupe '.uniqid());
				$eProof = $this->read();

				$hash = $this->createOperationGroup(120.0, 'Groupe du décor', lines: [
					[self::ACCOUNT_PURCHASE, \journal\Operation::DEBIT],
					[\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS, \journal\Operation::CREDIT],
				], eThirdParty: $eThirdParty, letter: $letter);

				$this->attachOperation($eProof, $hash)->validate();

				$this->assertTrue(OperationLib::exists($eProof, $hash), $label.' : le justificatif est rattaché');

				$eThirdPartyProof = $this->reload($eProof)['thirdParty'];

				$this->assertEquals($isFilled ? $eThirdParty['id'] : NULL, $eThirdPartyProof->empty() ? NULL : $eThirdPartyProof['id'], $label.' : '.($isFilled ? 'son tiers comble celui du justificatif' : 'le justificatif reste sans tiers'));

			}

		});

	}

	/** Un justificatif d'achat de 240 € sans fournisseur, posé sans `build()`, comme `ReadLib::write()` qui écrit ce que la lecture a relevé. */
	private function read(): Proof {

		$eProof = $this->depositOk();

		$values = [
			'reading' => Proof::READ,
			'direction' => Proof::IN,
			'nature' => Proof::INVOICE,
			'thirdPartyName' => 'Vendeur inconnu',
			'date' => $this->getFinancialYear()['startDate'],
			'amount' => 240.0,
		];

		foreach($values as $property => $value) {
			$eProof[$property] = $value;
		}

		ProofLib::update($eProof, array_keys($values));

		return $this->reload($eProof);

	}

}
?>
