<?php
namespace account;

/**
 * Sur la page des comptes de la précomptabilité, la case qui sépare les ventes aux particuliers et aux professionnels tient
 * sur une ligne au téléphone. La page a pour sujet les numéros de compte, et la case ne le redit pas à chaque profil. La
 * fiche d'un produit, où rien d'autre ne le dit, garde sa phrase entière.
 *
 * Rien n'est écrit en base : la configuration est posée en mémoire, sur F5.
 *
 * Lancement : dev/test package=account file=ConfigurationDissociation
 */
class ConfigurationDissociationTest extends \Test {

	public function testTheBoxIsShortOnThePageOfAccounts(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F5);
		\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);

		$html = new ConfigurationUi()->updatePreaccounting(
			$eStructure,
			new Configuration(['profileAccountNumber' => ['vegetable' => ['privateAccountNumber' => '701', 'proAccountNumber' => '702']], 'propertiesBreakdown' => []]),
			new \Collection(),
			new \financialYear\FinancialYear()
		);

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);

		$labels = [];

		foreach($document->querySelectorAll('input[name="accountDissociation"]') as $input) {
			$labels[] = trim($input->parentElement->textContent);
		}

		$this->assertTrue(count($labels) > 1, 'contrôle du décor : une case par profil');
		$this->assertEquals(['Dissocier particuliers et professionnels'], array_values(array_unique($labels)), 'la même phrase courte à chaque profil');

	}

}
?>
