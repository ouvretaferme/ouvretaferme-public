<?php
namespace company;

/**
 * Le décor du registre des justificatifs : la date du test et la ligne du registre d'un justificatif.
 *
 * Un trait, pour les deux classes qui n'ont pas à hériter l'une de l'autre. Il vit hors d'un `.t.php`, que le lanceur
 * instancierait (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait ProofRegisterFixture {

	const DATE = '2026-10-15 10:00:00';

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::DATE);

	}

	private function getRegister(\proof\Proof $eProof): ProofRegister {

		return ProofRegister::model()
			->select(ProofRegister::getSelection())
			->whereStructure($this->eStructure)
			->whereProof($eProof['id'])
			->get();

	}

}
?>
