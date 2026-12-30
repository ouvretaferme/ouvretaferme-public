<?php
namespace journal;

/**
 * La pièce comptable d'une écriture rattachée à un règlement s'échappe sur la page de l'écriture.
 *
 * La pièce est un texte libre que tout membre qui tient la comptabilité corrige sur place, sans filtre
 * à l'écriture. Quand l'écriture vient d'un règlement (vente, facture, facture électronique, cagnotte),
 * la page la montre dans le lien vers ce règlement, à la place de son nom.
 *
 * Décor : F5, exercice 2026 ouvert. L'écriture et sa pièce sont écrites en base ; le règlement est posé
 * sur l'écriture relue, en mémoire, faute de quoi il faudrait une vente, une facture, une facture
 * électronique et une cagnotte réelles pour une branche qui ne lit que leur identifiant.
 *
 * Lancement : dev/test package=journal file=OperationDocumentEscape
 */
class OperationDocumentEscapeTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const DOCUMENT = '"><img src=x onerror=alert(1)>';

	public function testPaymentDocumentIsEscaped(): void {

		// La page de l'écriture pose les emprunts de la structure, que le résumé lit sous le compte
		$eStructureInitial = \structure\Structure::getConnected();
		$eStructure = clone $eStructureInitial;
		$eStructure['loans'] = [];

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::DECOR[static::STRUCTURE]['owner'])->get());
		\structure\Structure::setConnected($eStructure);

		try {

			$eFinancialYear = $this->findFinancialYearByYear('2026');

			if($this->assertDecorPresent($eFinancialYear->notEmpty() and $eFinancialYear->acceptAdd() and JournalCodeLib::getForBilan()->notEmpty(), 'l\'exercice 2026 ouvert de F5 et un journal de bilan') === FALSE) {
				return;
			}

			$eOperationCreated = OperationLib::createFromValues([
				'financialYear' => $eFinancialYear['id'],
				'date' => $eFinancialYear['startDate'],
				'accountNumber' => '411',
				'accountLabel' => \account\AccountLabelLib::pad('411'),
				'journalCode' => JournalCodeLib::getForBilan()->first()['id'],
				'hash' => OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE),
				'description' => 'Règlement du décor',
				'document' => self::DOCUMENT,
				'type' => Operation::DEBIT,
				'amount' => 120.0,
			]);

			$this->assertEquals(self::DOCUMENT, Operation::model()->whereId($eOperationCreated['id'])->getValue('document'), 'la pièce est écrite telle quelle, sans filtre');

			$payments = [
				'vente' => new \payment\Payment(['id' => 1, 'source' => \payment\Payment::SALE, 'sale' => new \selling\Sale(['id' => 1])]),
				'facture' => new \payment\Payment(['id' => 1, 'source' => \payment\Payment::INVOICE, 'invoice' => new \selling\Invoice(['id' => 1])]),
				'facture électronique' => new \payment\Payment(['id' => 1, 'source' => \payment\Payment::INVOICING, 'invoicing' => new \invoicing\Invoicing(['id' => 1])]),
				'cagnotte' => new \payment\Payment(['id' => 1, 'source' => \payment\Payment::WALLET]),
			];

			foreach($payments as $source => $ePayment) {

				$eOperation = OperationLib::getByHash($eOperationCreated['hash'])->first();
				$eOperation['payment'] = $ePayment;
				$eOperation['wallet'] = new \payment\Wallet(['customer' => new \selling\Customer(['id' => 1])]);

				$html = new OperationReadUi()->getSummary($eOperation);

				$this->assertFalse(str_contains($html, '<img src=x'), $source.' : la pièce pose une balise dans la page');
				$this->assertTrue(str_contains($html, encode(self::DOCUMENT).'</a>'), $source.' : la pièce échappée manque au lien du règlement');

			}

		} finally {
			\structure\Structure::setConnected($eStructureInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

}
?>
