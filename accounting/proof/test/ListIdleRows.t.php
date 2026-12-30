<?php
namespace proof;

require_once __DIR__.'/../../../main/main/test/ListPressFixture.php';

/**
 * Au téléphone, un appui long coche un justificatif, et la feuille du socle atténue tant qu'on en coche les rangs qui n'ont
 * pas de case : la facture électronique reçue, que la vue « Achats » mêle aux justificatifs et qui se gère depuis sa fiche.
 *
 * Lancement : dev/test package=proof file=ListIdleRows
 */
class ListIdleRowsTest extends ProofFixtureTest {

	use \main\ListPressFixture;

	public function testAReceivedInvoiceHasNoCheckbox(): void {

		$this->connectAs(\structure\Role::FULL);

		$eProof = $this->reload($this->depositOk());

		$cProof = new \Collection([$eProof['id'] => $eProof]);
		ProofLib::fillList($cProof, ProofLib::getSearch(''), FolderLib::getAll(), []);

		$eInvoicing = $this->createInvoicingReceived(\journal\JournalSetting::HASH_LETTER_WRITE.uniqid(), 24.0);

		$list = fn(bool $write) => new ProofUi()->getPurchases([$eProof, $eInvoicing], [], 0, 1.0, ProofLib::getSearch(''), $write, FolderLib::getAll());

		$this->assertIdleRows(1, 1, $list(TRUE), 'le justificatif se coche, la facture reçue non');
		$this->assertGroupHeads(1, $list(TRUE), 'l\'intertitre du mois coche ses justificatifs');
		$this->assertIdleRows(0, 0, $list(FALSE), 'sans le droit d\'écrire, la liste n\'a pas d\'appui long');

	}

}
?>
