<?php
namespace journal;

class OperationReadUi {

	public function __construct() {
		\Asset::css('company', 'company.css');
		\Asset::css('journal', 'journal.css');
	}

	public function getHeader(Operation $eOperation): string {

		$context = '';

		if($eOperation->isLocked()) {
			$context .= \Asset::icon('lock-fill').' ';
		}

		if($eOperation['journalCode']->notEmpty()) {
			$context .= new JournalCodeUi()->getColoredButton($eOperation['journalCode']);
		} else {
			$context .= '<i>'.s("Pas de journal").'</i>';
		}

		$context .= ' | '.new OperationUi()->getTitle($eOperation, $eOperation['financialYear']);

		return \main\DesignUi::getPageHeader(
			s("Écriture"),
			context: $context,
			back: NULL,
			settings: $this->getUpdate($eOperation)
		);

	}

	public function getUpdate(Operation $eOperation): string {

		$list = [];

		// Mettre une saisie en modèle ne la touche pas : une écriture validée, ou que son
		// rattachement rend intouchable, se copie en trame comme les autres. Un groupe dont rien ne se
		// déduit n'offre pas le geste (page/operation.p.php pose le motif).
		if(new Pattern()->canCreate() and $eOperation['patternRefusal'] === NULL) {

			$list[] = '<a href="'.PatternUi::getDraftUrl($eOperation, 'operation').'" class="dropdown-item">'.
				s("Créer une trame").
			'</a>';

		}

		// Une écriture figée par une déclaration de TVA n'offre ni « Modifier » ni « Supprimer », sans entrée grisée pour le dire
		if($eOperation->canWrite() and $eOperation->isWrittenByClosing() and $eOperation['financialYear']->acceptAdd()) {
			$list[] = '<a href="'.\financialYear\FinancialYearUi::urlCheckByHash($eOperation['financialYear'], $eOperation['hash']).'" class="dropdown-item">'.s("Modifier ou supprimer <div>dans la clôture de l'exercice</div>", ['div' => '<div class="operations-action-more">']).'</a>';
		}

		if($eOperation['eOperationBearer']->notEmpty()) {

			$proofActions = new \proof\ProofUi()->getOperationActions($eOperation['eOperationBearer']);

			if($proofActions !== '') {
				$list[] = $proofActions;
			}

		}

		if($eOperation->canUpdate() === FALSE or $eOperation->canWrite() === FALSE or $eOperation->acceptWrite() === FALSE) {

			// Une écriture validée, déclarée en TVA ou d'un exercice clos ne change plus, mais le lien ne la modifie pas
			if($eOperation->canWrite() and $eOperation->acceptLinkWithoutEntry()) {
				$list[] = OperationWriteUi::getAttachLink($eOperation);
			}

			return $this->getDropdown($eOperation, $list);

		}

		if($eOperation->assertUpdateFromRead()) {

			$update = '<a href="'.\structure\StructureUi::urlConnected('/journal/operation:update').'&id='.$eOperation['id'].'" class="dropdown-item">'.
				s("Modifier l'écriture").
			'</a>';

		} else {
			$update = '';
		}

		// Rattacher à une opération bancaire
		if($eOperation->assertAttachCashflow()) {

			$bank = OperationWriteUi::getAttachLink($eOperation);

		} else {
			$bank = '';
		}

		if($update or $bank) {
			$list[] = $update.$bank;
		}

		$deleteUrl = OperationWriteUi::getDeleteUrl($eOperation, $eOperation->isLinkedToAssetAcquisition(), 'operation');

		if($deleteUrl !== '') {

			$delete = '<div class="dropdown-subtitle">'.\Asset::icon('exclamation-circle').'  '.s("Zone de danger").'  '.\Asset::icon('exclamation-circle').'</div>';
			$delete .= '<a href="'.$deleteUrl.'" class="dropdown-item">';
				// Le geste emporte l'écriture entière, comme dans la roue du livre-journal (JournalUi::displayActions())
				$delete .= s("Supprimer l'écriture");
			$delete .= '</a>';

			$list[] = $delete;
		}

		return $this->getDropdown($eOperation, $list);

	}

	private function getDropdown(Operation $eOperation, array $list): string {

		if(empty($list)) {
			return '';
		}

		return \main\DesignUi::getGear(join('<div class="dropdown-divider"></div>', $list), new OperationUi()->getTitle($eOperation, $eOperation['financialYear']));

	}

	public function getUtil(Operation $eOperation): string {

		$eStructure = \structure\Structure::getConnected();
		$asset = '';

		if($eOperation['cOperationAsset']->notEmpty()) {
			$asset .= $this->assetList($eOperation['cOperationAsset']);
		}

		// Une écriture figée par une déclaration de TVA ou par la clôture de son exercice reçoit encore sa fiche
		// (`Operation::acceptAttachAssetState()`)
		if(\asset\AssetLib::isAsset($eOperation['accountLabel']) and $eOperation->acceptAttachAssetState() and $eOperation->amountLeftToAttachToAsset() > 0) {

			$asset .= '<div class="mt-1 mb-2">';

				$content = '';

				if($eOperation['cOperationAsset']->empty()) {

					if(\asset\AssetLib::isGrant($eOperation['accountLabel'])) {
						$content .= s("Aucune fiche de subvention n'a encore été créée ou rattachée pour cette écriture.");
					} else {
						$content .= s("Aucune fiche d'immobilisation n'a encore été créée ou rattachée pour cette écriture.");
					}

				} else {

					if(\asset\AssetLib::isGrant($eOperation['accountLabel'])) {
						$content .= s("Seuls {value} de cette écriture sont rattachés à des subventions.", '<b>'.\util\TextUi::money($eOperation->amountAttachedToAsset()).'</b>');
					} else {
						$content .= s("Seuls {value} de cette écriture sont rattachés à des immobilisations.", '<b>'.\util\TextUi::money($eOperation->amountAttachedToAsset()).'</b>');
					}

				}

				$asset .= \main\DesignUi::getCallout('todo', $content);
			$asset .= '</div>';

		}

		$h = '';

		if($asset) {

			$actions = '';

			if($eOperation->assertCreateAsset()) {

				$actions .= '<a href="'.\structure\StructureUi::urlConnected('/asset/:create', $eStructure).'&operation='.$eOperation['id'].'" class="btn btn-outline-primary">';
					$actions .= \Asset::icon('plus-circle').' ';
					if(\asset\AssetLib::isInProgress($eOperation['accountLabel'])) {
						$actions .= s("Créer l'immobilisation en cours");
					} else if($eOperation['cOperationAsset']->empty()) {
						if(\asset\AssetLib::isGrant($eOperation['accountLabel'])) {
							$actions .= s("Créer la subvention");
						} else {
							$actions .= s("Créer l'immobilisation");
						}
					} else {
						if(\asset\AssetLib::isGrant($eOperation['accountLabel'])) {
							$actions .= s("Créer une subvention");
						} else {
							$actions .= s("Créer une immobilisation");
						}
					}
				$actions .= '</a>';
			}

			if($eOperation->canWrite() and $eOperation->acceptAttachAssetState() and $eOperation->acceptAttachAsset()) {

				$actions .= ' <a href="'.\structure\StructureUi::urlConnected('/asset/:attach', $eStructure).'&id='.$eOperation['id'].'" class="btn btn-outline-primary">';

					$actions .= \Asset::icon('link-45deg').' ';

					if(\asset\AssetLib::isInProgress($eOperation['accountLabel'])) {
						$actions .= s("Rattacher à une immobilisation en cours");
					} else if(\asset\AssetLib::isGrant($eOperation['accountLabel'])) {
						$actions .= s("Rattacher à une subvention");
					} else {
						$actions .= s("Rattacher à une immobilisation");
					}

				$actions .= '</a>';

			}

			$h .= \main\DesignUi::getTitle(
				'h3',
				\asset\AssetLib::isGrant($eOperation['accountLabel']) ? s("Subventions liées") : s("Immobilisations liées"),
				'<div>'.$actions.'</div>'
			);

			$h .= $asset;
		}

		return $h;
	}

	public function assetList(\Collection $cOperationAsset): string {

		$showAcquisitionDate = $cOperationAsset->find(fn($e) => \asset\AssetLib::isInProgress($e['asset']['accountLabel']) === FALSE)->notEmpty();

		$eStructure = \structure\Structure::getConnected();

		$h = '<div class="stick-sm util-overflow-md mb-2">';
			$h .= '<table class="tr-even tr-hover">';
				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th class="text-center td-min-content">'.s("#").'</th>';
						$h .= '<th>'.s("N° de compte").'</th>';
						if($showAcquisitionDate) {
							$h .= '<th>'.s("Date d'acquisition").'</th>';
						}
						$h .= '<th>'.s("Libellé").'</th>';
						$h .= '<th class="text-end">'.s("Valeur d'acquisition").'</th>';
						$h .= '<th class="text-end">'.s("Montant rattaché").'</th>';
						$h .= '<th></th>';
					$h .= '</tr>';
				$h .= '</thead>';

				foreach($cOperationAsset as $eOperationAsset) {

					$eAsset = $eOperationAsset['asset'];

					$h .= '<tr>';
						$h .= '<td class="text-center td-min-content">';
							$h .= '<a href="'.\structure\StructureUi::urlConnected('/immobilisation/'.$eAsset['id'], $eStructure).'" class="btn btn-outline-number">';
								$h .= encode($eAsset['id']);
							$h .= '</a>';
						$h .= '</td>';
						$h .= '<td>'.encode($eAsset['accountLabel']).'</td>';
						if($showAcquisitionDate) {
							$h .= '<td>'.($eAsset['acquisitionDate'] ? \util\DateUi::numeric($eAsset['acquisitionDate']) : '-').'</td>';
						}
						$h .= '<td>'.encode($eAsset['description']).'</td>';
						$h .= '<td class="text-end">'.\util\TextUi::money($eAsset['value']).'</td>';
						$h .= '<td class="text-end">'.\util\TextUi::money($eOperationAsset['amount']).'</td>';
						$h .= '<td class="text-center">';

						$h .= $this->getUnattach($eStructure, $eOperationAsset, 'btn btn-outline-primary');

						$h .= '</td>';
					$h .= '</tr>';

				}

				$h .= '<tr>';
					$h .= '<th colspan="5">'.s("Total rattaché à l'écriture").'</th>';
					$h .= '<th class="text-end">'.\util\TextUi::money(round($cOperationAsset->sum(fn($e) => $e['amount']), 2)).'</th>';
				$h .= '</tr>';
			$h .= '</table>';
		$h .= '</div>';

		return $h;

	}

	private function getUnattach(\structure\Structure $eStructure, OperationAsset $eOperationAsset, string $class): string {

		$eAsset = $eOperationAsset['asset'];
		$eOperation = $eOperationAsset['operation'];

		if($eOperation->canWrite() === FALSE or $eOperationAsset->acceptUnattach() === FALSE) {
			return '';
		}

		if($eOperationAsset['mode'] === OperationAsset::ADD) {

			if(\asset\AssetLib::isInProgress($eOperation['accountLabel'])) {

				$confirm = s("Dissocier l'immobilisation en cours {value} de l'écriture ? Sa valeur d'acquisition ne tiendra plus compte de cette écriture.", encode($eAsset['description']));

			} else if(\asset\AssetLib::isGrant($eOperation['accountLabel'])) {

				$confirm = s("Dissocier la subvention {value} de l'écriture ? Son montant ne tiendra plus compte de cette écriture.", encode($eAsset['description']));

			} else {

				$confirm = s("Dissocier l'immobilisation {value} de l'écriture ? Sa valeur d'acquisition ne tiendra plus compte de cette écriture.", encode($eAsset['description']));

			}

		} else {

			if(\asset\AssetLib::isInProgress($eOperation['accountLabel'])) {

				$confirm = s("Dissocier l'immobilisation en cours {value} de l'écriture ?", encode($eAsset['description']));

			} else if(\asset\AssetLib::isGrant($eOperation['accountLabel'])) {

				$confirm = s("Dissocier la subvention {value} de l'écriture ?", encode($eAsset['description']));

			} else {

				$confirm = s("Dissocier l'immobilisation {value} de l'écriture ?", encode($eAsset['description']));

			}

		}

		return '<a data-ajax="'.\structure\StructureUi::urlConnected('/asset/:unattach', $eStructure).'" post-operation="'.$eOperation['id'].'" post-id="'.$eAsset['id'].'" class="'.$class.'" data-confirm="'.$confirm.'">'.s("Dissocier").'</a>';

	}

	public function getLinked(Operation $eOperation): string {

		if(
			($eOperation['cOperationHash']->empty() or $eOperation['cOperationHash']->count() < 2)
			and $eOperation['cOperationCashflow']->empty()
		) {
			return '';
		}

		$eStructure = \structure\Structure::getConnected();

		$h = '';

		if($eOperation['cOperationCashflow']->notEmpty()) {

			$h .= '<h3>';
				$h .= p("Opération bancaire liée", "Opérations bancaires liées", $eOperation['cOperationCashflow']->count());
				$h .= '  <span class="badge badge-primary">'.$eOperation['cOperationCashflow']->count().'</span>';
			$h .= '</h3>';

			$h .= '<div id="cashflow-list" class="stick-sm util-overflow-md mb-2">';

				$h .= '<table class="tr-even tr-hover">';

					$h .= '<thead class="thead-sticky">';
						$h .= '<tr>';

							$h .= '<th class="td-vertical-align-middle">';
								$h .= s("Date");
							$h .= '</th>';
							$h .= '<th class="td-vertical-align-middle">';
								$h .= s("Libellé");
							$h .= '</th>';
							$h .= '<th class="text-end td-vertical-align-top hide-md-up td-min-content">'.s("Montant").'</th>';
							$h .= '<th class="text-end td-vertical-align-top hide-sm-down td-min-content">'.s("Débit (D)").'</th>';
							$h .= '<th class="text-end td-vertical-align-top hide-sm-down td-min-content">'.s("Crédit (C)").'</th>';
						$h .= '</tr>';
					$h .= '</thead>';

					$h .= '<tbody>';

						foreach($eOperation['cOperationCashflow']->getColumnCollection('cashflow') as $eCashflow) {

							$details = [];

							$h .= '<tr name="cashflow-'.$eCashflow['id'].'">';

								$h .= '<td class="td-vertical-align-top td-min-content">';
									$h .= \util\DateUi::numeric($eCashflow['date']);
								$h .= '</td>';

								$h .= '<td class="td-vertical-align-top color-primary">';

									$h .= '<div class="cashflow-item-description">';

										$h .= '<a href="'.\bank\CashflowUi::url($eCashflow).'">'.encode($eCashflow->getMemo()).'</a>';

										if($details) {
											$h .= '<div class="cashflow-item-details">'.implode(' ', $details).'</a>';
										}

									$h .= '</div>';

								$h .= '</td>';

								$h .= '<td class="text-end t-highlight td-vertical-align-top hide-md-up">';
									$h .= \util\TextUi::money($eCashflow['amount']);
								$h .= '</td>';

								$h .= '<td class="text-end t-highlight td-vertical-align-top hide-sm-down">';
									$h .= $eCashflow['type'] === \bank\Cashflow::DEBIT ? \util\TextUi::money(abs($eCashflow['amount'])) : '';
								$h .= '</td>';

								$h .= '<td class="text-end t-highlight td-vertical-align-top hide-sm-down">';
									$h .= $eCashflow['type'] === \bank\Cashflow::CREDIT ? \util\TextUi::money(abs($eCashflow['amount'])) : '';
								$h .= '</td>';

							$h .= '</tr>';
						}

					$h .= '</tbody>';
				$h .= '</table>';
			$h .= '</div>';

		}

		if($eOperation['cOperationHash']->notEmpty()) {

			$h .= '<h3>';
				$h .= s("Groupe d'écritures");
				$h .= '  <span class="badge badge-primary">'.$eOperation['cOperationHash']->count().'</span>';
			$h .= '</h3>';

			$h .= '<div class="bg-background">';
				$h .= new \journal\JournalUi()->list(
					$eStructure,
					NULL,
					$eOperation['cOperationHash'],
					$eOperation['financialYear'],
					readonly: TRUE,
					proofTags: $eStructure->canProof(),
					displayOccurred: FALSE, // Le résumé au-dessus la dit déjà, sous la date de l'écriture
				);
			$h .= '</div>';
		}

		return $h;

	}

	/**
	 * $isExcludingVat dit si le montant de la ligne est hors taxe, ce que seul son groupe établit : une ligne de TVA
	 * qui s'y rattache (`operation.p.php`).
	 */
	public function getSummary(Operation $eOperation, bool $isExcludingVat = TRUE): string {

		$eStructure = \structure\Structure::getConnected();

		// Un compte absent du plan de l'exercice n'a pas d'intitulé
		$eAccount = $eOperation['account?']()->fetch(eFinancialYear: $eOperation['financialYear']);

		$h = '<div class="util-block stick-xs mb-2">';
			$h .= '<dl class="util-presentation util-presentation-2">';

			$h .= '<dt>'.OperationUi::p('accountLabel')->label.'</dt>';
				$h .= '<dd>';
					$h .= '<span class="badge badge-reference">'.encode($eOperation['accountLabel']).'</span>';
					$h .= $eAccount->empty() ? '' : ' - '.encode($eAccount['description']);
					// La fiche sert aussi le registre des immobilisations : seul l'écran dont la page prépare les emprunts (`LoanLib::getByAccounts()`) y mène
					foreach($eStructure['loans'][$eOperation['accountLabel']] ?? new \Collection() as $eLoan) {
						// Le nom, lien pris dans la ligne sous le compte, se souligne au repos, comme tout lien posé dans un div d'une valeur d'util-presentation (component.css)
						$h .= '<div class="font-sm">'.\Asset::icon('bank').' '.s("<detail>Compte de l'emprunt</detail> {value}", ['detail' => '<span class="util-presentation-detail">', 'value' => '<a href="'.\loan\LoanUi::url($eLoan, $eStructure).'">'.encode($eLoan['name']).'</a>']).'</div>';
					}
				$h .= '</dd>';

				$h .= '<dt>'.OperationUi::p('paymentDate')->label.'</dt>';
				$h .= '<dd>';
					if($eOperation['paymentDate'] !== NULL) {
						$h .= \util\DateUi::numeric($eOperation['paymentDate']);
					}
				$h .= '</dd>';

				$h .= '<dt>'.OperationUi::getWriteLabel('date', $eOperation['financialYear']).'</dt>';
				$h .= '<dd>';
					$h .= \util\DateUi::numeric($eOperation['date']);
					$h .= ' - '.($eOperation['financialYear']->isCashReceipts() ? s("Année {value}", $eOperation['financialYear']->getLabel()) : s("Exercice {value}", $eOperation['financialYear']->getLabel()));
					if($eOperation['occurredAt'] !== $eOperation['date']) {
						$h .= '<div class="util-annotation">'.JournalUi::getOccurred($eOperation['occurredAt']).'</div>';
					}
				$h .= '</dd>';

				$h .= '<dt>'.OperationUi::p('paymentMethod')->label.'</dt>';
				$h .= '<dd>';
					if($eOperation['paymentMethod']->notEmpty()) {
						$h .= encode($eOperation['paymentMethod']['name']);
					}
				$h .= '</dd>';

				$h .= '<dt>'.($isExcludingVat ? OperationUi::p('amount')->label : s("Montant")).'</dt>';
				$h .= '<dd>'.\util\TextUi::money($eOperation['amount']).'</dd>';

				$h .= '<dt>'.OperationUi::getWriteLabel('type', $eOperation['financialYear']).'</dt>';
				$h .= '<dd>'.OperationUi::getTypeValue($eOperation, $eOperation['financialYear']).'</dd>';
				$h .= '<dt>'.OperationUi::p('description')->label.'</dt>';
				$h .= '<dd>';

					$description = encode($eOperation['description']);
					if($eOperation->acceptUpdateQuick()) {

						$eOperation->setQuickAttribute('structure', $eStructure['id']);
						$eOperation->setQuickAttribute('property', 'description');
						$h .= $eOperation->quick('description', $description, validate: ['canUpdate', 'acceptUpdateQuick']);

					} else {

						$h .= $description;

					}
					$h .= '</dd>';

				$h .= '<dt>'.OperationUi::getWriteLabel('document', $eOperation['financialYear']).'</dt>';
				$h .= '<dd>';
					if($eOperation['document'] === NULL) {

						$document = '<i>'.($eOperation['financialYear']->isCashReceipts() ? s("Non renseigné") : s("Non renseignée")).'</i>';

						if($eOperation->acceptUpdateQuick()) {

							$eOperation->setQuickAttribute('structure', $eStructure['id']);
							$eOperation->setQuickAttribute('property', 'document');
							$h .= $eOperation->quick('document', $document, validate: ['canUpdate', 'acceptUpdateQuick']);

						} else {

							$h .= $document;

						}

					} else if($eOperation['payment']->notEmpty() or $eOperation['cash']->notEmpty()) {

						$h .= $this->getDocumentLink($eStructure, $eOperation);

					} else {

						if($eOperation->acceptUpdateQuick()) {

							$eOperation->setQuickAttribute('structure', $eStructure['id']);
							$eOperation->setQuickAttribute('property', 'document');
							$h .= $eOperation->quick('document', encode($eOperation['document']), validate: ['canUpdate', 'acceptUpdateQuick']);

						} else {

							$h .= encode($eOperation['document']);

						}

					}
				$h .= '</dd>';


				$h .= '<dt>'.OperationUi::p('thirdParty')->label.'</dt>';
				$h .= '<dd>';

					if($eOperation['thirdParty']->notEmpty()) {

						$thirdParty = encode($eOperation['thirdParty']->getName());

					} else {

						$thirdParty = '<i>'.s("Non indiqué").'</i>';

					}

					if($eOperation->acceptUpdateQuick()) {

						$eOperation->setQuickAttribute('structure', $eStructure['id']);
						$eOperation->setQuickAttribute('property', 'thirdParty');
						$h .= $eOperation->quick('thirdParty', $thirdParty, validate: ['canUpdate', 'acceptUpdateQuick']);

					} else {

						$h .= $thirdParty;

					}

					$h .= '</dd>';
				$h .= '<dt>'.s("Créée").'</dt>';
				$h .= '<dd>'.s("le {date} par {name}", ['name' => ($eOperation['createdBy']->notEmpty() ? $eOperation['createdBy']->getName() : '-'), 'date' => \util\DateUi::numeric($eOperation['createdAt'], \util\DateUi::DATE_HOUR_MINUTE)]).'</dd>';

			$h .= '</dl>';
		$h .= '</div>';

		return $h;

	}

	/** La pièce d'une écriture née d'un règlement ou d'un cahier de caisse mène à la vente, à la facture ou à l'opération du cahier, une chaine vide pour les autres. */
	private function getDocumentLink(\structure\Structure $eStructure, Operation $eOperation): string {

		if($eOperation['payment']->notEmpty()) {

			$url = match($eOperation['payment']['source']) {
				\payment\Payment::SALE => \selling\SaleUi::url($eOperation['payment']['sale']),
				\payment\Payment::INVOICE => \selling\InvoiceUi::url($eOperation['payment']['invoice']),
				\payment\Payment::INVOICING => \invoicing\InvoicingUi::url($eOperation['payment']['invoicing']),
				\payment\Payment::WALLET => \selling\CustomerUi::url($eOperation['wallet']['customer']),
			};

			$document = $eOperation['document'] ? encode($eOperation['document']) : match($eOperation['payment']['source']) {
				\payment\Payment::SALE => \selling\SaleUi::getName($eOperation['payment']['sale']),
				\payment\Payment::INVOICE => \selling\InvoiceUi::getName($eOperation['payment']['invoice']),
				\payment\Payment::INVOICING => \invoicing\InvoicingUi::getName($eOperation['payment']['invoicing']),
				\payment\Payment::WALLET => \payment\WalletUi::getText($eOperation['wallet']['source']),
			};

			if($eOperation['payment']['source'] === \payment\Payment::INVOICING) {
				$document = \Asset::image('main', 'facturation-electronique-logo.png', ['style' => 'height: 1rem; margin-right: 0.5rem;']).$document;
			}

			return '<a href="'.$url.'">'.$document.'</a>';

		}

		if($eOperation['cash']->notEmpty()) {
			return '<a href="'.\structure\StructureUi::urlCash(eStructure: $eStructure).'&register='.$eOperation['cash']['register']['id'].'&id='.$eOperation['cash']['id'].'">'.\cash\CashUi::getName($eOperation['cash']).'</a>';
		}

		return '';

	}

	/** Le nom de l'onglet : la date de l'écriture, comme le titre de la roue du livre-journal. */
	public static function getEntryName(array $entry): string {
		return ($entry['common']['date'] !== NULL) ? s("Écriture du {value}", \util\DateUi::numeric($entry['common']['date'])) : s("Écriture à plusieurs dates");
	}

	public function getEntryHeader(\structure\Structure $eStructure, array $entry): string {

		$eOperationFrozen = $entry['eOperationFrozen'];
		$eFinancialYear = $entry['eOperationFirst']['financialYear'];
		$year = \financialYear\FinancialYearUi::getYear($eFinancialYear);

		$context = $entry['isOpening'] ? s("À-nouveaux de l'exercice {value}", $year) : s("Exercice {value}", $year);

		if($eOperationFrozen->notEmpty()) {

			$context = \Asset::icon('lock-fill').' '.match($eOperationFrozen->getFrozenReason()) {
				'financialYear' => $entry['isOpening'] ? $context.' · '.s("Exercice clos") : s("Exercice {value} clos", $year),
				'number' => s("Validée").' · '.$context,
				'vatDeclaration' => s("Déclarée en TVA").' · '.$context,
			};

		}

		return \main\DesignUi::getPageHeader(
			s("Écriture"),
			context: $context,
			back: \structure\StructureUi::urlJournal($eStructure, $eFinancialYear).'/livre-journal',
		);

	}

	/**
	 * La fiche d'une écriture en partie double, la même depuis n'importe laquelle de ses lignes : ce qu'elles ont en commun, les
	 * gestes, puis les lignes.
	 *
	 * @param array $entry OperationLib::getEntryWithLines()
	 * @param Operation $eOperation La ligne de l'adresse, qui porte ce que la page a lu pour les gestes de l'écriture
	 */
	public function getEntry(\structure\Structure $eStructure, array $entry, Operation $eOperation): string {

		$record = $this->getEntryRecord($eStructure, $entry, $eOperation['eOperationBearer']);
		$actions = $this->getEntryActions($eStructure, $entry, $eOperation);

		$h = ($actions === '') ? $record : \main\DesignUi::getLayoutAside($record, $actions, 'md');

		$h .= \main\DesignUi::getTitle('h3', s("Lignes").' '.\main\DesignUi::getCounter($entry['total']), class: 'mt-2');
		$h .= $this->getEntryLines($eStructure, $entry);

		return $h;

	}

	protected function getEntryRecord(\structure\Structure $eStructure, array $entry, Operation $eOperationBearer): string {

		$eOperationFirst = $entry['cOperation']->first();

		$rows = [
			[s("Libellé"), $this->getEntryDescription($eStructure, $entry)],
			[s("Date"), $this->getEntryDate($entry)],
			[s("Journal"), $this->getEntryJournal($entry)],
			[s("Pièce"), $this->getEntryDocument($eStructure, $entry)],
			// Une écriture déséquilibrée a deux totaux, que le pied de ses lignes dit
			[s("Total"), ($entry['totalDebit'] === $entry['totalCredit']) ? \util\TextUi::money($entry['totalDebit']) : ''],
			[s("Tiers"), $this->getEntryThirdParty($eStructure, $entry)],
			[s("Paiement"), $entry['isPaymentCommon'] ? $this->getPayment($eOperationFirst) : ''],
			[p("Opération bancaire", "Opérations bancaires", max(1, $entry['cCashflow']->count())), $this->getEntryCashflows($entry['cCashflow'])],
			[s("Justificatif"), $eOperationBearer->notEmpty() ? new \proof\ProofUi()->getOperationTags($eOperationBearer, TRUE) : ''],
			[s("Numéro d'écriture"), (string)$entry['number']],
			[s("Créée"), $this->getEntryCreated($entry)],
		];

		$h = '';

		foreach($rows as [$label, $value]) {
			if($value !== '') {
				$h .= \main\DesignUi::getRecordItem($label, $value);
			}
		}

		return \main\DesignUi::getRecord('<ul class="util-record-list">'.$h.'</ul>', fit: 'wide');

	}

	private function getEntryDescription(\structure\Structure $eStructure, array $entry): string {

		if($entry['common']['description'] === NULL) {
			return $this->getSeveral(s("Plusieurs libellés"));
		}

		return $this->getEntryUpdate($eStructure, $entry, 'description', encode($entry['common']['description']));

	}

	private function getEntryDate(array $entry): string {

		$common = $entry['common'];

		$h = ($common['date'] !== NULL) ? \util\DateUi::numeric($common['date']) : $this->getSeveral(s("Plusieurs dates"));

		if($common['occurredAt'] !== NULL) {
			$h .= '<div class="util-annotation">'.JournalUi::getOccurred($common['occurredAt']).'</div>';
		} else if(in_array('occurredAt', $entry['several'], TRUE)) {
			$h .= '<div class="util-annotation">'.s("Plusieurs dates de survenance").'</div>';
		}

		return $h;

	}

	private function getEntryJournal(array $entry): string {

		$eJournalCode = $entry['common']['journalCode'];

		if($eJournalCode->notEmpty()) {
			return new JournalCodeUi()->getColoredButton($eJournalCode).' '.encode($eJournalCode['name']);
		}

		if(in_array('journalCode', $entry['several'], TRUE)) {
			return $this->getSeveral(s("Plusieurs journaux"));
		}

		// Le journal qu'une partie des lignes n'a pas se lit sur celles qui l'ont
		return in_array('journalCode', $entry['divergent'], TRUE) ? '' : s("Pas de journal");

	}

	private function getEntryDocument(\structure\Structure $eStructure, array $entry): string {

		$document = $entry['common']['document'];

		if($document !== NULL) {

			$link = $this->getDocumentLink($eStructure, $entry['cOperation']->first());

			return ($link !== '') ? $link : $this->getEntryUpdate($eStructure, $entry, 'document', encode($document));

		}

		if(in_array('document', $entry['several'], TRUE)) {
			return $this->getSeveral(s("Plusieurs pièces"));
		}

		if(in_array('document', $entry['divergent'], TRUE)) {
			return '';
		}

		return $this->getEntryUpdate($eStructure, $entry, 'document', '<span class="util-empty">'.s("Non renseignée").'</span>');

	}

	private function getEntryThirdParty(\structure\Structure $eStructure, array $entry): string {

		$eThirdParty = $entry['common']['thirdParty'];

		if($eThirdParty->notEmpty()) {
			return $this->isEntryUpdatable($entry, 'thirdParty') ?
				$this->getEntryUpdate($eStructure, $entry, 'thirdParty', encode($eThirdParty['name'])) :
				JournalUi::getThirdPartyLink($eThirdParty);
		}

		if(in_array('thirdParty', $entry['several'], TRUE)) {
			return $this->getSeveral(s("Plusieurs tiers"));
		}

		// Seul tiers de l'écriture, mais pas pour toutes ses lignes : il se lit sur la sienne
		if(in_array('thirdParty', $entry['divergent'], TRUE)) {
			return '';
		}

		if($this->isEntryUpdatable($entry, 'thirdParty') === FALSE) {
			return '<span class="util-empty">'.s("Non renseigné").'</span>';
		}

		return $this->getEntryUpdate($eStructure, $entry, 'thirdParty', s("Choisir un tiers"), 'btn btn-sm btn-outline-primary');

	}

	private function getPayment(Operation $eOperation): string {

		$payment = [];

		if($eOperation['paymentDate'] !== NULL) {
			$payment[] = \util\DateUi::numeric($eOperation['paymentDate']);
		}

		if($eOperation['paymentMethod']->notEmpty()) {
			$payment[] = encode($eOperation['paymentMethod']['name']);
		}

		return implode(' · ', $payment);

	}

	private function getEntryCashflows(\Collection $cCashflow): string {

		$h = '';

		foreach($cCashflow as $eCashflow) {

			$amount = \util\TextUi::money(abs($eCashflow['amount']));

			$h .= '<div>';
				$h .= '<a href="'.\bank\CashflowUi::url($eCashflow).'">'.\util\DateUi::numeric($eCashflow['date']).' · '.encode($eCashflow->getMemo()).'</a>';
				$h .= '<div class="util-annotation">'.match($eCashflow['type']) {
					\bank\Cashflow::DEBIT => s("{value}, débit", $amount),
					\bank\Cashflow::CREDIT => s("{value}, crédit", $amount),
				}.'</div>';
			$h .= '</div>';

		}

		return $h;

	}

	private function getEntryCreated(array $entry): string {

		if($entry['isCreatedAtCommon'] and $entry['isCreatedByCommon']) {
			return $this->getCreated($entry['cOperation']->first());
		}

		if($entry['isCreatedByCommon']) {
			return $this->getSeveral(s("Plusieurs dates"));
		}

		return $this->getSeveral($entry['isCreatedAtCommon'] ? s("Plusieurs personnes") : s("Plusieurs dates et plusieurs personnes"));

	}

	private function getCreated(Operation $eOperation): string {

		$date = \util\DateUi::numeric($eOperation['createdAt'], \util\DateUi::DATE_HOUR_MINUTE);

		if($eOperation['createdBy']->empty()) {
			return s("le {value}", $date);
		}

		return s("le {date} par {name}", ['date' => $date, 'name' => $eOperation['createdBy']->getName()]);

	}

	private function getSeveral(string $text): string {
		return '<span class="color-muted">'.$text.'</span>';
	}

	private function isEntryUpdatable(array $entry, string $property): bool {

		// Et non first(), qui reprendrait au début le parcours des lignes en cours (getEntryLines())
		$eOperation = $entry['eOperationFirst'];

		return (
			$eOperation->canUpdate() and
			$eOperation->canWrite() and
			($entry['eOperationQuick'][$property]->notEmpty() or isset($entry['propertiesCommon'][$property]))
		);

	}

	/**
	 * Une valeur de la tête et sa correction : sur place quand une seule ligne la porte, sinon dans le panneau qui l'écrit sur
	 * toutes les lignes. `common` y fait relire à l'enregistrement que toutes ont encore la même.
	 */
	private function getEntryUpdate(\structure\Structure $eStructure, array $entry, string $property, string $value, string $class = 'util-quick'): string {

		if($this->isEntryUpdatable($entry, $property) === FALSE) {
			return $value;
		}

		$eOperationQuick = $entry['eOperationQuick'][$property];

		if($eOperationQuick->notEmpty()) {
			return $this->getLineUpdate($eStructure, $eOperationQuick, $property, $value, $class);
		}

		$url = \structure\StructureUi::urlConnected('/journal/operation:updatePropertyCollection', $eStructure).'&'.http_build_query(['ids' => [$entry['cOperation']->first()['id']], 'property' => $entry['propertiesCommon'][$property], 'common' => 1]);

		return '<a href="'.encode($url).'" class="'.$class.'">'.$value.'</a>';

	}

	private function getLineUpdate(\structure\Structure $eStructure, Operation $eOperation, string $property, string $value, string $class = 'util-quick'): string {

		$eOperation->setQuickAttribute('structure', $eStructure['id']);
		$eOperation->setQuickAttribute('property', $property);

		return $eOperation->quick($property, $value, $class, validate: ['canUpdate', 'acceptUpdateQuick']);

	}

	protected function getEntryActions(\structure\Structure $eStructure, array $entry, Operation $eOperation): string {

		$eOperationFirst = $entry['cOperation']->first();
		$eFinancialYear = $eOperationFirst['financialYear'];

		$discs = '';
		$items = '';
		$danger = '';

		if($entry['acceptBatch'] and $eOperationFirst->assertUpdateFromRead()) {
			$discs .= \main\DesignUi::getDiscLink(s("Modifier"), 'pencil', ['href' => \structure\StructureUi::urlConnected('/journal/operation:update').'&id='.$eOperationFirst['id']]);
		}

		if($eOperation['eOperationBearer']->notEmpty()) {

			$proofActions = new \proof\ProofUi()->getOperationRecordActions($eOperation['eOperationBearer']);

			$discs .= $proofActions['disc'];
			$items .= $proofActions['items'];

		}

		// Mettre une écriture en modèle ne la touche pas : validée ou figée, elle se copie en trame comme les autres. Celle dont
		// rien ne se déduit n'offre pas le geste (page/operation.p.php pose le motif)
		if(new Pattern()->canCreate() and $eOperation['patternRefusal'] === NULL) {
			$items .= '<a href="'.PatternUi::getDraftUrl($eOperationFirst, 'operation').'" class="dropdown-item">'.s("Créer une trame").'</a>';
		}

		// Une écriture validée, déclarée en TVA ou d'un exercice clos ne change plus, mais le lien ne la modifie pas
		if($entry['acceptBatch'] ? $eOperationFirst->assertAttachCashflow() : ($eOperationFirst->canWrite() and $eOperationFirst->acceptLinkWithoutEntry())) {
			$items .= OperationWriteUi::getAttachLink($eOperationFirst);
		}

		if($entry['acceptBatch'] and $entry['eOperationFirst']->acceptLockView()) {
			$items .= OperationWriteUi::getLockLink($entry['eOperationFirst']);
		}

		$items .= '<a href="'.\structure\StructureUi::urlJournal($eStructure, $eFinancialYear).'/livre-journal?hash='.$eOperationFirst['hash'].'" class="dropdown-item">'.s("Voir cette écriture seule dans le livre-journal").'</a>';

		if($eOperationFirst->canWrite() and $eOperationFirst->isWrittenByClosing() and $eFinancialYear->acceptAdd()) {
			$danger .= '<a href="'.\financialYear\FinancialYearUi::urlCheckByHash($eFinancialYear, $eOperationFirst['hash']).'" class="dropdown-item">'.s("Modifier ou supprimer <div>dans la clôture de l'exercice</div>", ['div' => '<div class="operations-action-more">']).'</a>';
		}

		if($entry['acceptBatch']) {

			// Le retour sur cette page, après la suppression, n'aurait plus d'écriture à montrer : `origin` le dit à l'action
			$deleteUrl = OperationWriteUi::getDeleteUrl($entry['eOperationCashflow']->notEmpty() ? $entry['eOperationCashflow'] : $eOperationFirst, $entry['isFoundingAsset'], 'operation');

			if($deleteUrl !== '') {
				$danger .= '<a href="'.$deleteUrl.'" class="dropdown-item">'.s("Supprimer l'écriture").'</a>';
			}

		}

		return '<div class="util-record-actions util-discs">'.$discs.\main\DesignUi::getDiscMore($items, $danger).'</div>';

	}

	protected function getEntryLines(\structure\Structure $eStructure, array $entry): string {

		$thirdParties = [];

		foreach($entry['cOperation'] as $eOperation) {
			$thirdParties[$eOperation['id']] = $this->getLineThirdParty($eStructure, $entry, $eOperation);
		}

		$hasThirdParty = (array_filter($thirdParties) !== []);

		$h = '<div class="stick-sm">';

			$h .= '<table class="util-table-stack util-list-cards journal-record-lines">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Compte").'</th>';
						$h .= '<th>'.s("Intitulé").'</th>';
						if($hasThirdParty) {
							$h .= '<th>'.s("Tiers").'</th>';
						}
						$h .= '<th class="text-end t-highlight">'.s("Débit").'</th>';
						$h .= '<th class="text-end t-highlight">'.s("Crédit").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($entry['cOperation'] as $eOperation) {
						$h .= $this->getEntryLine($eStructure, $entry, $eOperation, $hasThirdParty ? $thirdParties[$eOperation['id']] : NULL);
					}

				$h .= '</tbody>';

				$h .= $this->getEntryFoot($entry, $hasThirdParty ? 3 : 2);

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/** `$thirdParty` est la cellule de la colonne « Tiers », NULL quand aucune ligne n'a le sien. */
	private function getEntryLine(\structure\Structure $eStructure, array $entry, Operation $eOperation, ?string $thirdParty): string {

		$isCredit = ($eOperation['type'] === Operation::CREDIT);
		$accountDescription = $eOperation['accountInYear']->empty() ? NULL : $eOperation['accountInYear']['description'];
		$amount = \util\TextUi::money($eOperation['amount']);

		// Le crédit en retrait, comme sur un journal
		$h = '<tr class="util-table-stack-lead td-vertical-align-top'.($isCredit ? ' journal-record-credit' : '').'">';

			$h .= '<td class="td-min-content util-table-stack-ahead">';
				$h .= '<div class="journal-record-account">'.new \overview\CommonUi()->getDropdownClass($eStructure, $eOperation['financialYear'], $eOperation['accountLabel'], $accountDescription, isBadge: TRUE, items: $this->getLineItems($eStructure, $entry, $eOperation)).'</div>';
			$h .= '</td>';

			$h .= '<td class="util-list-subject">';
				$h .= '<div class="journal-record-label">';

					// Un compte absent du plan, sans parent, n'a pas d'intitulé : le libellé de la ligne le remplace
					$h .= encode($accountDescription ?? $eOperation['description']);

					$details = $this->getLineDetails($eStructure, $entry, $eOperation, $accountDescription !== NULL);

					if($details !== []) {
						$h .= '<div class="util-annotation">'.implode(' ', array_map(fn(string $detail) => '<span class="journal-record-detail">'.$detail.'</span>', $details)).'</div>';
					}

					foreach($eStructure['loans'][$eOperation['accountLabel']] ?? new \Collection() as $eLoan) {
						$h .= '<div class="util-annotation">'.\Asset::icon('bank').' '.s("Compte de l'emprunt {value}", '<a href="'.\loan\LoanUi::url($eLoan, $eStructure).'">'.encode($eLoan['name']).'</a>').'</div>';
					}

					$h .= $this->getLineAssets($eStructure, $eOperation);

				$h .= '</div>';
			$h .= '</td>';

			if($thirdParty !== NULL) {
				$h .= '<td>'.$thirdParty.'</td>';
			}

			$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text" data-label="'.s("débit").'">'.($isCredit ? '' : $amount).'</td>';
			$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text" data-label="'.s("crédit").'">'.($isCredit ? $amount : '').'</td>';

		$h .= '</tr>';

		return $h;

	}

	/**
	 * Ce que le menu du compte fait sur cette seule ligne : ses trois corrections, même quand la tête dit la valeur, et la page du
	 * tiers quand son nom, dans la fiche, ouvre sa correction.
	 */
	private function getLineItems(\structure\Structure $eStructure, array $entry, Operation $eOperation): string {

		// Une écriture d'une seule ligne se corrige en tête
		if($entry['cOperation']->count() === 1 or $eOperation->canUpdate() === FALSE) {
			return '';
		}

		$h = '';

		if($eOperation->acceptUpdateQuick()) {

			$h .= $this->getLineUpdate($eStructure, $eOperation, 'description', s("Modifier le libellé de la ligne"), 'dropdown-item');

			if($eOperation['document'] === NULL or $this->getDocumentLink($eStructure, $eOperation) === '') {
				$h .= $this->getLineUpdate($eStructure, $eOperation, 'document', s("Modifier la pièce de la ligne"), 'dropdown-item');
			}

			$h .= $this->getLineUpdate($eStructure, $eOperation, 'thirdParty', s("Modifier le tiers de la ligne"), 'dropdown-item');

		}

		$isNameUpdatable = in_array('thirdParty', $entry['divergent'], TRUE) ?
			in_array('thirdParty', $eOperation['propertiesQuick'], TRUE) :
			$this->isEntryUpdatable($entry, 'thirdParty');

		if($eOperation['thirdParty']->notEmpty() and $isNameUpdatable) {
			$h .= '<a href="'.\structure\StructureUi::urlConnected('/thirdParty/:view', $eStructure).'&id='.$eOperation['thirdParty']['id'].'" class="dropdown-item">'.s("Voir la page du tiers").'</a>';
		}

		return $h;

	}

	/** Ce que la tête ne dit pas pour cette ligne, et ce que la ligne corrige elle-même. */
	private function getLineDetails(\structure\Structure $eStructure, array $entry, Operation $eOperation, bool $hasAccountDescription): array {

		$details = [];
		$getText = fn(string $text) => '<span class="journal-record-detail-text">'.$text.'</span>';

		if(in_array('date', $entry['divergent'], TRUE)) {
			$details[] = $getText(\util\DateUi::numeric($eOperation['date']));
		}

		if(in_array('occurredAt', $entry['divergent'], TRUE) and $eOperation['occurredAt'] !== $eOperation['date']) {
			$details[] = $getText(JournalUi::getOccurred($eOperation['occurredAt']));
		}

		if(in_array('journalCode', $entry['divergent'], TRUE) and $eOperation['journalCode']->notEmpty()) {
			$details[] = $getText(new JournalCodeUi()->getColoredButton($eOperation['journalCode']));
		}

		$isQuick = fn(string $property) => in_array($property, $eOperation['propertiesQuick'], TRUE);

		// Un libellé qui n'est que le numéro de la pièce n'ajoute rien à la pièce
		if($hasAccountDescription and $eOperation['description'] !== $eOperation['document'] and in_array('description', $entry['divergent'], TRUE)) {

			$description = $getText(encode($eOperation['description']));
			$details[] = $isQuick('description') ? $this->getLineUpdate($eStructure, $eOperation, 'description', $description) : $description;

		}

		$documentDate = ($entry['isDocumentDateCommon'] === FALSE and $eOperation['documentDate'] !== NULL) ? \util\DateUi::numeric($eOperation['documentDate']) : NULL;

		if($eOperation['document'] !== NULL and in_array('document', $entry['divergent'], TRUE)) {

			$link = $this->getDocumentLink($eStructure, $eOperation);
			$value = ($link !== '') ? $link : encode($eOperation['document']);
			$document = $getText(($documentDate !== NULL) ? s("Pièce {value} du {date}", ['value' => $value, 'date' => $documentDate]) : s("Pièce {value}", $value));

			$details[] = ($isQuick('document') and $link === '') ? $this->getLineUpdate($eStructure, $eOperation, 'document', $document) : $document;

		} else if($documentDate !== NULL) {
			$details[] = $getText(s("Pièce du {value}", $documentDate));
		}

		if($entry['isPaymentCommon'] === FALSE) {

			$payment = $this->getPayment($eOperation);

			if($payment !== '') {
				$details[] = $getText(s("Paiement {value}", $payment));
			}

		}

		if($eOperation['isTaxed']) {
			$details[] = $getText(s("TVA {value}", \util\TextUi::pc($eOperation['vatRate'], 2)));
		}

		if($entry['isCreatedAtCommon'] === FALSE or $entry['isCreatedByCommon'] === FALSE) {
			$details[] = $getText(s("Créée {value}", $this->getCreated($eOperation)));
		}

		return $details;

	}

	private function getLineThirdParty(\structure\Structure $eStructure, array $entry, Operation $eOperation): string {

		$isQuick = (in_array('thirdParty', $eOperation['propertiesQuick'], TRUE) and $eOperation->canUpdate());

		if($eOperation['thirdParty']->empty()) {
			return $isQuick ? $this->getLineUpdate($eStructure, $eOperation, 'thirdParty', s("Choisir un tiers"), 'btn btn-xs btn-outline-primary') : '';
		}

		if(in_array('thirdParty', $entry['divergent'], TRUE) === FALSE) {
			return '';
		}

		return $isQuick ? $this->getLineUpdate($eStructure, $eOperation, 'thirdParty', encode($eOperation['thirdParty']['name'])) : JournalUi::getThirdPartyLink($eOperation['thirdParty']);

	}

	/** Les fiches d'immobilisation ou de subvention de la ligne, puis les gestes d'une ligne qui en attend une. */
	private function getLineAssets(\structure\Structure $eStructure, Operation $eOperation): string {

		$h = '';

		foreach($eOperation['cOperationAsset'] as $eOperationAsset) {

			$eAsset = $eOperationAsset['asset'];
			$url = \structure\StructureUi::urlConnected('/immobilisation/'.$eAsset['id'], $eStructure);

			$value = \util\TextUi::money($eAsset['value']);
			$attached = \util\TextUi::money($eOperationAsset['amount']);

			$h .= '<div class="mt-1">';
				$h .= '<a href="'.$url.'" class="btn btn-xs btn-outline-number">'.$eAsset['id'].'</a> <a href="'.$url.'">'.encode($eAsset['description']).'</a>';
				if($eAsset['accountLabel'] !== $eOperation['accountLabel']) {
					$h .= '<div class="util-annotation">'.s("Compte {value}", encode($eAsset['accountLabel'])).'</div>';
				}
				$h .= '<div class="util-annotation">'.(($eAsset['acquisitionDate'] !== NULL) ? s("Acquisition le {date} pour {value}", ['date' => \util\DateUi::numeric($eAsset['acquisitionDate']), 'value' => $value]) : s("Valeur de {value}", $value)).'</div>';
				$h .= '<div class="util-annotation">'.(($eOperationAsset['amount'] === $eOperation['amount']) ? s("{value} rattachés", $attached) : s("{value} rattachés sur {total}", ['value' => $attached, 'total' => \util\TextUi::money($eOperation['amount'])])).'</div>';
				$h .= $this->getUnattach($eStructure, $eOperationAsset, 'btn btn-xs btn-outline-primary');
			$h .= '</div>';

		}

		if($eOperation['cOperationAsset']->count() > 1) {
			$h .= '<div class="util-annotation mt-1">'.s("{value} rattachés au total", \util\TextUi::money($eOperation['cOperationAsset']->sum(fn(OperationAsset $eOperationAsset) => $eOperationAsset['amount']))).'</div>';
		}

		if($eOperation['isAssetExpected']) {

			if($eOperation['cOperationAsset']->empty()) {
				$h .= '<div class="util-annotation">'.($eOperation['isGrant'] ? s("Aucune fiche de subvention") : s("Aucune fiche d'immobilisation")).'</div>';
			}

			$h .= '<div class="journal-list-asset-actions">'.\asset\AssetUi::getOperationActions($eStructure, $eOperation).'</div>';

		}

		return $h;

	}

	private function getEntryFoot(array $entry, int $columns): string {

		$balance = round($entry['totalDebit'] - $entry['totalCredit'], 2);

		$h = '<tfoot>';

			if($entry['gap'] !== 0.0) {
				$h .= '<tr>';
					$h .= '<td colspan="'.($columns + 2).'" class="text-end util-table-stack-block"><b class="util-text-state util-deck-accent-danger">'.s("{value} d'écart entre débit et crédit", \util\TextUi::money(abs($entry['gap']))).'</b></td>';
				$h .= '</tr>';
			}

			$h .= '<tr class="tr-bold util-table-stack-total">';
				$h .= '<td colspan="'.$columns.'" class="util-list-subject">'.s("Totaux");
					if($entry['gap'] === 0.0) {
						$h .= ' <span class="util-annotation">'.match($balance <=> 0.0) {
							1 => s("Solde débiteur de {value}", \util\TextUi::money($balance)),
							-1 => s("Solde créditeur de {value}", \util\TextUi::money(abs($balance))),
							0 => s("soldé"),
						}.'</span>';
					}
				$h .= '</td>';
				$h .= '<td class="text-end t-highlight util-table-stack-pair" data-label="'.s("Débit").'">'.\util\TextUi::money($entry['totalDebit']).'</td>';
				$h .= '<td class="text-end t-highlight util-table-stack-pair" data-label="'.s("Crédit").'">'.\util\TextUi::money($entry['totalCredit']).'</td>';
			$h .= '</tr>';

		$h .= '</tfoot>';

		return $h;

	}

}
