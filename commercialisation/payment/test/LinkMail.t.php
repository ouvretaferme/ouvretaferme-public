<?php
namespace payment;

/**
 * L'e-mail qui envoie un lien de paiement au client (`LinkUi::sentLinkToClient()`), dans sa version texte et dans sa
 * version HTML : le nom de la pièce et le montant y sont les mêmes, et la version texte n'affiche aucune entité HTML.
 *
 * Décor : une facture d'acompte de `FixtureLib::F1`, en mémoire, dont le nom porte une apostrophe. Rien n'est écrit en
 * base et rien ne part.
 *
 * Lancement : dev/test package=payment file=LinkMail
 */
class LinkMailTest extends \Test {

	public function testTheTextVersionHasNoEntity(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		if($this->assertDecorPresent($eStructure->notEmpty(), 'la structure #'.\structure\FixtureLib::F1.' existe') === FALSE) {
			return;
		}

		$eInvoice = new \selling\Invoice([
			'structure' => $eStructure,
			'number' => 'A&B-12',
			'profile' => \selling\Invoice::DEPOSIT,
			'priceIncludingVat' => 1240.5,
		]);

		[, $text, $html] = LinkUi::sentLinkToClient(new Link([
			'source' => Link::INVOICE,
			'invoice' => $eInvoice,
			'amountIncludingVat' => 1240.5,
			'url' => 'https://example.org/paiement?a=1&b=2',
		]));

		$name = \selling\InvoiceUi::getName($eInvoice);

		$this->assertEquals('Facture d\'acompte A&amp;B-12', $name, 'témoin : `getName()` rend du HTML, dont le numéro est déjà encodé');

		$this->assertTrue(str_contains($text, 'Référence : Facture d\'acompte A&B-12'."\n"), 'la version texte nomme la pièce ('.$text.')');
		$this->assertTrue(str_contains($text, 'Montant : '.\util\TextUi::money(1240.5)."\n"), 'la version texte dit le montant');
		$this->assertTrue(str_contains($text, 'https://example.org/paiement?a=1&b=2'), 'la version texte donne le lien tel quel');
		$this->assertEquals(0, preg_match('/&(#\d+|[a-z]+);/', $text), 'la version texte affiche une entité HTML ('.$text.')');

		$this->assertTrue(str_contains($html, $name), 'la version HTML nomme la pièce, son numéro encodé une seule fois');

	}

}
?>
