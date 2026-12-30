<?php
namespace cash;

class BankObserverLib {

	/**
	 * Les mouvements qui viennent d'arriver en banque portent peut-être un versement qu'un cahier relié attend. Rien
	 * n'est demandé au prestataire, seules jouent les passes de versement de l'import du cahier sur ce qu'il a déjà rapporté.
	 * Les encaissements et les remboursements attendent l'import du cahier.
	 *
	 * Un versement n'y prend que le mouvement qui nomme le partenaire, l'abonnement qu'un virement paie étant prévenu après.
	 *
	 * Les mouvements sont validés avant cet appel, hors de toute transaction (`TransactionLib::runIsolated()`) : un échec du
	 * cahier est signalé et ne les défait pas. Les fails sont coupés, celui d'une passe se lirait sinon dans le FailWatch de
	 * la page bancaire, qui refuserait un import réussi. Le versement resté en attente est repris à l'import suivant, de la
	 * banque ou du cahier.
	 */
	public static function cashflowImported(\structure\Structure $eStructure, \Collection $cCashflow): void {

		\Fail::disable();

		try {

			$cRegister = RegisterLib::getActive()->find(fn($eRegister) => $eRegister->isLinked());

			foreach($cRegister as $eRegister) {

				try {
					ImportLib::logReconciliations($eRegister, $eRegister->getPartner(), TransactionLib::reconciliatePayouts($eRegister, onlyNamed: TRUE, onlyPayouts: TRUE), automatic: \user\ConnectionLib::isLogged() === FALSE);
				} catch(\Throwable $e) {
					trigger_error('Cash payouts reconciliation after bank import fails for structure #'.$eStructure['id'].', register #'.$eRegister['id'].': '.get_class($e).' '.$e->getMessage());
				}

			}

		} finally {
			\Fail::enable();
		}

	}

}
?>
