<?php
namespace financialYear;

class FecUi {

	public function getAttestation(\structure\Structure $eStructure): string {

		if(FinancialYearSetting::hasFecAttestation() === FALSE) {
			return '';
		}

		// Des littéraux du code, écrits tels quels comme le texte qui les entoure : ils ne viennent d'aucune saisie.
		$attestation = FinancialYearSetting::$fecAttestation;

		$libPdf = new \financialYear\PdfUi();

		$h = \main\PdfUi::getHeader();

		$h .= \main\PdfUi::getStructure(
			$eStructure,
			s("Attestation de conformité FEC"),
			$libPdf->getPeriod($eStructure, $eStructure['eFinancialYear'])
		);

		$h .= '<table class="pdf-table-bordered">';

			$h .= '<tbody>';
				$h .= '<tr>';
					$h .= '<td style="border: none; background-color: transparent;">';

						$h .= '<h3 class="mt-4">'.s("Texte de référence").'</h3>';
						$h .= '<p>'.s("Article A-47 A-1 du Livre des Procédures Fiscales, modifié par l'arrêté du 29 juillet 2013 sur le Contrôle Fiscal des Comptabilités Informatisées.").'</p>';

						$h .= '<p class="mt-3">'.s("Par la présente, {legalName} atteste que la structure du Fichier des Écritures Comptables (FEC) qui est géré par le site {siteName}.org est conforme aux spécifications techniques de l'Administration Fiscale en application du texte cité en référence.", ['legalName' => $attestation['legalName']]).'</p>';

						$h .= '<p class="mt-3">'.s("La présente attestation est à produire auprès de l'Administration fiscale sur sa demande pour justifier de la conformité des logiciels utilisés pour l'entité :").'</p>';

						$h .= '<ul style="list-style-type: none;">';
							$h .= '<li>'.s("Raison sociale : {value}", encode($eStructure['legalName'] ?? $eStructure['name'])).'</li>';
							$h .= '<li>'.s("Adresse : {value}", $eStructure->getLegalAddress('html')).'</li>';
						$h .= '</ul>';

						$h .= '<p class="mt-3">'.s("Fait à {city}, le {value}", ['city' => $attestation['city'], 'value' => \util\DateUi::numeric(\Clock::date())]).'</p>';
						$h .= '<p>'.s("{signatory}, {quality} de {legalName}", ['signatory' => $attestation['signatory'], 'quality' => $attestation['quality'], 'legalName' => $attestation['legalName']]).'</p>';
					$h .= '</td>';
				$h .= '</tr>';
			$h .= '</tbody>';

		$h .= '</table>';


		$h .= \main\PdfUi::getFooter($eStructure, note: s("Attestation émise par {legalName}.", ['legalName' => $attestation['legalName']]));

		return $h;

	}

	/**
	 * Le panneau d'un exercice choisi dans la liste des documents, qui n'est pas toujours celui de la session.
	 */
	public function getView(\structure\Structure $eStructure, FinancialYear $eFinancialYear, array $data): \Panel {

		$h = '';

		if($eFinancialYear->isClosed() === FALSE) {

			$h .= \main\DesignUi::getCallout('info', s("L'exercice {value} n'est pas encore clôturé. Son FEC est <b>provisoire</b>, il peut encore changer jusqu'à la clôture. L'administration fiscale peut tout de même vous le demander lors d'un contrôle, pour la TVA par exemple.", $eFinancialYear->getLabel()));


		}

		$h .= $this->nonComplianceCheck($eStructure, $eFinancialYear, $data['hasSiren'], $data['noJournal'], $data['noDocument'], $data['journalBalance'], $data['cJournalCode']);


		if($eFinancialYear->isClosed()) {
			$h .= '<div class="util-table-icon mb-1">'.\Asset::icon('info-circle').' '.s("Pensez à joindre une notice explicative à votre FEC.").'</div>';
		}

		$h .= '<div class="flex-buttons">';

			$h .= '<a class="btn btn-primary" data-ajax-download data-waiter href="'.\structure\StructureUi::urlConnected('/financialYear/fec:download').'&id='.$eFinancialYear['id'].'">';
				$h .= \Asset::icon('filetype-txt').' '.s("Format TXT");
			$h .= '</a>';

			$h .= '<a class="btn btn-outline-primary" data-ajax-download data-waiter href="'.\structure\StructureUi::urlConnected('/financialYear/fec:downloadCsv').'&id='.$eFinancialYear['id'].'">';
				$h .= \Asset::icon('filetype-csv').' '.s("Format CSV");
			$h .= '</a>';

		$h .= '</div>';

		return new \Panel(
			id: 'panel-fec-view',
			title: s("Générer votre fichier des écritures comptables"),
			body: $h,
			close: 'passthrough',
		);
	}

	/**
	 * Les non-conformités qui tiennent à des écritures, celles que leur correction lève.
	 */
	private function countOperationNonCompliance(int $noJournal, int $noDocument, array $journalBalance): int {

		$nonCompliance = 0;

		if($noJournal > 0) {
			$nonCompliance ++;
		}

		if($noDocument > 0) {
			$nonCompliance ++;
		}

		foreach($journalBalance as $balance) {
			if($balance[\journal\Operation::DEBIT] !== $balance[\journal\Operation::CREDIT]) {
				$nonCompliance ++;
			}
		}

		return $nonCompliance;

	}

	private function nonComplianceCheck(\structure\Structure $eStructure, FinancialYear $eFinancialYear, bool $hasSiren, int $noJournal, int $noDocument, array $journalBalance, \Collection $cJournalCode): string {

		$operationNonCompliances = $this->countOperationNonCompliance($noJournal, $noDocument, $journalBalance);
		$nonCompliances = $operationNonCompliances + ($hasSiren ? 0 : 1);
		$h = '';

		if($nonCompliances === 0) {

			$h .= '<div class="util-block-success">'.s("Aucune non-conformité n'a été détectée dans le FEC de cet exercice.").'</div>';

		} else {

			$message = p("{value} non-conformité a été détectée dans le FEC de cet exercice.", "{value} non-conformités ont été détectées dans le FEC de cet exercice.", $nonCompliances);

			if($operationNonCompliances > 0) {

				if($eFinancialYear->isClosed()) {
					$message .= ' '.s("Vous ne pouvez plus modifier les écritures d'un exercice clôturé.");
				} else if($eStructure->canManageAccounting()) {
					$message .= ' '.s("Corrigez les écritures concernées si elles sont encore modifiables.");
				}

			}

			$h .= \main\DesignUi::getCallout('warning', $message);

		}

		$h .= '<h3>'.s("Points de vérification").'</h3>';

		$h .= '<table class="tr-hover tr-even">';
			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Critère").'</th>';
					$h .= '<th class="text-center td-min-content">'.s("Statut").'</th>';
					$h .= '<th>'.s("Détails").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';
				$h .= '<tr>';

					$h .= '<td>'.s("Présence du numéro SIREN").'</td>';
					$h .= '<td class="text-center td-min-content">';
					if($hasSiren) {
						$h .= $this->getYes();
					} else {
						$h .= $this->getNo();
					}
					$h .= '</td>';
					$h .= '<td>';
						if($hasSiren === FALSE) {
							$h .= s("Non renseigné");
							if($eStructure->canManage()) {
								$h .= '<div class="util-annotation">'.s("<link>Renseignez le SIRET de votre structure</link>", ['link' => '<a href="/structure/structure:update?id='.$eStructure['id'].'">']).'</div>';
							}
						} else {
							$h .= s("SIREN {value}", encode(mb_substr($eStructure['siret'], 0, 9)));
						}
					$h .= '</td>';
				$h .= '</tr>';

				$h .= '<tr>';
					$h .= '<td>'.s("Journaux").'</td>';
					$h .= '<td class="text-center td-min-content">';
					if($noJournal === 0) {
						$h .= $this->getYes();
					} else {
						$h .= $this->getNo();
					}
					$h .= '</td>';
					$h .= '<td>';
						if($noJournal > 0) {
						 $h .= p("{value} écriture n'a pas de journal", "{value} écritures n'ont pas de journal", $noJournal);
							$h .= '<div class="util-annotation">'.s("<link>Voir les écritures concernées</link>", ['link' => '<a href="'.\structure\StructureUi::urlJournal($eStructure).'/livre-journal?journalCode=-1">']).'</div>';
						}
					$h .= '</td>';
				$h .= '</tr>';

				$h .= '<tr>';
					$h .= '<td>'.s("Pièces comptables").'</td>';
					$h .= '<td class="text-center td-min-content">';
					if($noDocument === 0) {
						$h .= $this->getYes();
					} else {
						$h .= $this->getNo();
					}
					$h .= '</td>';
					$h .= '<td>';
						if($noDocument > 0) {
							$h .= $eStructure->acceptProof()
								? p("{value} écriture n'a ni pièce comptable ni justificatif", "{value} écritures n'ont ni pièce comptable ni justificatif", $noDocument)
								: p("{value} écriture n'a pas de pièce comptable", "{value} écritures n'ont pas de pièce comptable", $noDocument);
							$h .= '<div class="util-annotation">'.s("<link>Voir les écritures concernées</link>", ['link' => '<a href="'.\structure\StructureUi::urlJournal($eStructure).'/livre-journal?hasDocument=0">']).'</div>';
						} else {
							$h .= $eStructure->acceptProof()
								? s("Toutes les écritures non validées ont une pièce comptable ou un justificatif.")
								: s("Toutes les écritures non validées ont une pièce comptable.");
						}
					$h .= '</td>';
				$h .= '</tr>';

				foreach($journalBalance as $journal) {

					if($journal['journalCode']->notEmpty()) {
						$eJournalCode = $cJournalCode[$journal['journalCode']['id']];
					} else {
						$eJournalCode = new \journal\JournalCode();
					}

					$h .= '<tr>';
						$h .= '<td>';
							if($eJournalCode->empty()) {
								$h .= s("Équilibre des écritures sans journal");
							} else {
								$h .= s("Équilibre du journal « {value} »", encode($eJournalCode['name']));
							}
						$h .= '</td>';
						$h .= '<td class="text-center td-min-content">';
							if($journal[\journal\Operation::CREDIT] === $journal[\journal\Operation::DEBIT]) {
								$h .= $this->getYes();
							} else {
								$h .= $this->getNo();
							}
						$h .= '</td>';
						$h .= '<td>';
							if($journal[\journal\Operation::CREDIT] !== $journal[\journal\Operation::DEBIT]) {

								$amount = abs($journal[\journal\Operation::CREDIT] - $journal[\journal\Operation::DEBIT]);
								if($journal[\journal\Operation::DEBIT] > $journal[\journal\Operation::CREDIT]) {
									$direction = s("Solde débiteur");
								} else {
									$direction = s("Solde créditeur");
								}

								$h .= s("Déséquilibre de {amount} ({balance})", [
									'amount' => \util\TextUi::money($amount),
									'balance' => $direction,
								]);

								if($eJournalCode->empty()) {

									$h .= '<div class="util-annotation">'.s("<link>Voir les écritures sans journal</link>", ['link' => '<a href="'.\structure\StructureUi::urlJournal($eStructure).'/livre-journal?journalCode=-1">']).'</div>';

								} else {

									$h .= '<div class="util-annotation">'.s("<link>Voir les écritures du journal</link>", ['link' => '<a href="'.\structure\StructureUi::urlJournal($eStructure).'/livre-journal?journalCode='.$eJournalCode['id'].'">']).'</div>';

								}
							} else {

								if($eJournalCode->notEmpty()) {

									$h .= s("Ce journal est équilibré.");

 								} else {

									$h .= s("Les écritures sont équilibrées mais devraient se trouver dans des journaux.");

								}

							}
						$h .= '</td>';
					$h .= '</tr>';

				}
			$h .= '</thead>';
		$h .= '</table>';

		return $h;

	}

	private function getYes(): string {
		return '<span class="color-success">'.\Asset::icon('check-lg').'</span>';
	}
	private function getNo(): string {
		return '<span class="color-danger">'.\Asset::icon('x-lg').'</span>';
	}

}
?>
