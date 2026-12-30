<?php
namespace journal;

/**
 * Ce que le journal écrit d'une saisie s'échappe.
 *
 * L'intertitre de chaque compte du grand livre porte la description du compte, que tout membre de la
 * structure peut saisir. Le refus de supprimer un acompte repris nomme les pièces qui le reprennent, et le
 * numéro d'une facture électronique reçue vient du document que le fournisseur a émis.
 *
 * Lancement : dev/test package=journal file=JournalEscape
 */
class JournalEscapeTest extends \Test {

	public function testBookAccountLabelIsEscaped(): void {

		$book = [
			'accounts' => [
				[
					'account' => '40100000',
					'label' => '<script>alert(1)</script>Fournisseurs & co',
					'debit' => 0.0,
					'credit' => 0.0,
					'balance' => 0.0,
					'operations' => [],
					'chunks' => [0 => []],
				],
			],
			'loans' => [],
			'confined' => FALSE,
			'hasBalance' => FALSE,
		];

		$html = new BookUi()->getBook(new \structure\Structure(['id' => PHP_INT_MAX]), $book, new \financialYear\FinancialYear(), FALSE);

		$this->assertFalse(str_contains($html, '<script>'), 'balise de la description du compte écrite telle quelle');
		$this->assertTrue(str_contains($html, '40100000</span> &lt;script&gt;alert(1)&lt;/script&gt;Fournisseurs &amp; co'), 'description du compte échappée absente de l\'intertitre');

	}

	public function testAdvanceTakenOverDocumentsAreEscaped(): void {

		$message = AlertUi::getError('Operation::deleteAdvanceTakenOver', [])(documents: ['"><img src=x onerror=alert(1)>', 'FA-2026-12']);

		$this->assertFalse(str_contains($message, '<img'), 'le numéro de pièce pose une balise dans le message');
		$this->assertTrue(str_contains($message, '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;, FA-2026-12'), 'numéros de pièce échappés absents du message');

	}

	public function testTakeoverDocumentsAreEscaped(): void {

		foreach(['payment', 'final'] as $reason) {

			$message = AlertUi::getError('Operation::deleteTakeover', [])(reason: $reason, documents: ['"><img src=x onerror=alert(1)>', 'FA-2026-12'], payments: 1);

			$this->assertFalse(str_contains($message, '<img'), $reason.' : le numéro de pièce pose une balise dans le message');
			$this->assertTrue(str_contains($message, '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;, FA-2026-12'), $reason.' : numéros de pièce échappés absents du message');

		}

	}

}
?>
