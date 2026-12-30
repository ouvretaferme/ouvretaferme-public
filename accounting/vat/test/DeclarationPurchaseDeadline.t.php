<?php
namespace vat;

/**
 * Le rappel du contrôle à écrire : le délai de l'article 208, I de l'annexe II au CGI sur le règlement d'une facture
 * perdue ou laissée à son règlement (DeclarationPurchaseLib::isOmitted()).
 *
 * Il échoue volontairement DEADLINE_NOTICE_IN_MONTHS mois avant DEADLINE_UNCHECKED_UNTIL, sans qu'aucun code n'ait
 * changé, comme CerfaVersions. La classe hérite de \Test, dont l'horloge est celle de la machine : sous
 * \preaccounting\FecFixtureTest, qui fige la sienne en décembre 2026, le rappel ne viendrait jamais. Le calendrier du
 * préavis, lui, se vérifie à des dates données dans DeclarationPurchase.
 *
 * Lancement : dev/test package=vat file=DeclarationPurchaseDeadline
 */
class DeclarationPurchaseDeadlineTest extends \Test {

	public function testTheCheckIsNotDueToday(): void {

		$this->assertFalse(\Clock::isSet(), 'témoin : la date lue est celle de la machine');

		$this->assertFalse(
			DeclarationPurchaseLib::isDeadlineCheckDue(),
			'écrire avant le '.DeclarationPurchaseLib::DEADLINE_UNCHECKED_UNTIL.' le contrôle du délai de l\'article 208, I de l\'annexe II au CGI, qui agit au calcul de la déclaration : une facture laissée à son règlement dont le droit est né en 2025 est prise par une déclaration déposée à partir de cette date'
		);

	}

}
?>
