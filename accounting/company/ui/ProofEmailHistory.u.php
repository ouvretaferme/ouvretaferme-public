<?php
namespace company;

/**
 * L'écran du journal des e-mails reçus sur les adresses de dépôt, dans l'administration de Ouvretaferme. Il dit
 * pourquoi un e-mail n'est pas arrivé dans une structure, et l'expéditeur et la note de spam de ceux qui y sont
 * arrivés.
 */
class ProofEmailHistoryUi {

	const URL = '/company/admin/proofEmail';

	public function getSearchForm(\Search $search, array $counts): string {

		$reasons = [];

		foreach(array_keys($counts['reasons']) as $reason) {
			$reasons[$reason] = self::getReason($reason);
		}

		return \main\AdminUi::getSearch($search, [
			['name' => 'id', 'group' => s("Structure"), 'text' => s("Structure n° {value}", '{value}'), 'pattern' => \main\AdminUi::NUMBER],
			['name' => 'name', 'group' => s("Structure"), 'text' => s("Structure contenant {value}", '{value}'), 'pattern' => \main\AdminUi::TEXT],
			['name' => 'reason', 'group' => s("Motif"), 'values' => $reasons, 'details' => array_map(\util\TextUi::number(...), $counts['reasons']), 'chips' => TRUE],
		], self::URL, s("Structure, motif"), $counts['total']);

	}

	public function getList(\Collection $cProofEmailHistory, \Search $search, array $counts, int $page): string {

		if($counts['total'] === 0) {
			return \main\DesignUi::getBlockEmpty($search->notEmpty() ? s("Aucun e-mail ne correspond à cette recherche") : s("Aucun e-mail reçu"));
		}

		if($cProofEmailHistory->empty()) {
			return '<div class="util-empty">'.s("Aucun e-mail.").'</div>';
		}

		\Asset::css('company', 'company.css');

		// En cartes dès 991 px : la colonne de l'expéditeur, en text-break, n'aurait plus que quelques signes à côté du nom.
		// La date y ferme la seconde rangée, et la feuille la remet en première colonne dans le tableau.
		$h = '<div class="util-table util-table-hover util-table-stack util-table-stack-md-down util-table-stack-compact util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list company-proof-emails">';

			$h .= '<div class="util-table-head">';
				$h .= '<div class="util-table-stack-headed-subject">'.s("Structure").'</div>';
				$h .= '<div class="util-table-stack-table-only">'.s("Expéditeur").'</div>';
				$h .= '<div class="text-end">'.s("Note de spam").'</div>';
				$h .= '<div class="util-table-stack-table-only util-table-edge-start company-proof-emails-date">'.s("Reçu le").'</div>';
				$h .= '<div class="util-table-stack-table-only util-table-edge-end">'.s("Motif").'</div>';
				$h .= '<div class="util-table-stack-card-only"></div>';
			$h .= '</div>';

			// L'expéditeur et l'adresse visée sont le texte d'un tiers, qui choisit l'adresse et peut falsifier l'expéditeur : ni lien ni mailto
			foreach($cProofEmailHistory as $eProofEmailHistory) {

				$eStructure = $eProofEmailHistory['structure'];
				$isAccepted = ($eProofEmailHistory['reason'] === NULL);

				$h .= '<div class="util-table-row'.($eStructure->empty() ? '' : ' util-table-row-open').'">';

					$h .= '<div class="util-list-subject">';
						if($eStructure->empty()) {
							$h .= '<span class="color-muted">'.s("Aucune structure").'</span>';
						} else {
							$h .= '<a href="/structure/admin/?id='.$eStructure['id'].'" class="util-table-row-name">'.\structure\StructureUi::getAdminName($eStructure).'</a>';
							$h .= '<div class="util-annotation util-table-stack-table-only">'.s("#{value}", $eStructure['id']).'</div>';
						}
					$h .= '</div>';

					// Un e-mail refusé garde en carte son expéditeur et l'adresse visée entiers, qui disent quoi corriger
					$h .= '<div class="text-break util-table-stack-muted '.($isAccepted ? 'util-table-stack-truncate' : 'util-table-stack-block').'">';
						if($eStructure->notEmpty()) {
							$h .= '<span class="util-table-stack-card-only">'.s("#{value}", $eStructure['id']).' · </span>';
						}
						if($eProofEmailHistory['fromEmail'] !== NULL) {
							$h .= \user\UserUi::getBreakableEmail($eProofEmailHistory['fromEmail']);
						}
						if($eProofEmailHistory['recipient'] !== NULL) {
							$h .= '<div class="util-annotation'.($isAccepted ? ' util-table-stack-table-only' : '').'">'.s("à {value}", \user\UserUi::getBreakableEmail($eProofEmailHistory['recipient'])).'</div>';
						}
					$h .= '</div>';

					$h .= '<div class="text-end util-table-stack-action util-table-stack-action-text">';
						if($eProofEmailHistory['spamScore'] !== NULL) {
							$h .= \util\TextUi::number($eProofEmailHistory['spamScore'], 2);
						}
					$h .= '</div>';

					$h .= '<div class="util-list-state util-table-edge-start util-table-stack-muted company-proof-emails-date">'.\util\DateUi::numeric($eProofEmailHistory['createdAt'], \util\DateUi::DATE_HOUR_MINUTE).'</div>';

					$h .= '<div class="util-table-edge-end'.($isAccepted ? ' hide-sm-down' : '').'">'.$this->getBadge($eProofEmailHistory['reason']).'</div>';

					$h .= '<div class="util-table-stack-action util-table-stack-card-only">';
						// Un e-mail sans structure garde la place du chevron, qui aligne les notes sous 768 px
						$h .= $eStructure->empty() ? \Asset::icon('chevron-right', ['class' => 'not-visible']) : '<a href="/structure/admin/:get?id='.$eStructure['id'].'">'.\Asset::icon('chevron-right').'</a>';
					$h .= '</div>';

				$h .= '</div>';

			}

		$h .= '</div>';

		return \main\AdminUi::getBlock($h).\util\TextUi::pagination($page, $counts['total'] / ProofEmailHistoryLib::PER_PAGE);

	}

	protected function getBadge(?string $reason): string {

		return match($reason) {
			NULL => '<span class="badge badge-success badge-text-md-down">'.self::getReason(ProofEmailHistoryLib::ACCEPTED).'</span>',
			ProofEmailHistory::SPAM => '<span class="badge badge-warning">'.self::getReason($reason).'</span>',
			ProofEmailHistory::UNKNOWN_ADDRESS, ProofEmailHistory::NO_RECIPIENT, ProofEmailHistory::CLOSED, ProofEmailHistory::NO_SENDER => '<span class="badge badge-danger">'.self::getReason($reason).'</span>',
		};

	}

	/**
	 * Le motif, et « accepté » qui n'en est pas un en base (`reason` vide).
	 */
	public static function getReason(string $reason): string {

		return match($reason) {
			ProofEmailHistoryLib::ACCEPTED => s("Accepté"),
			default => self::p('reason')->values[$reason],
		};

	}

	public static function p(string $property): \PropertyDescriber {

		$d = ProofEmailHistory::model()->describer($property, [
			'reason' => s("Motif"),
		]);

		switch($property) {

			case 'reason' :
				$d->values = [
					ProofEmailHistory::SPAM => s("Note de spam trop haute"),
					ProofEmailHistory::UNKNOWN_ADDRESS => s("Adresse inconnue"),
					ProofEmailHistory::NO_RECIPIENT => s("Aucune adresse de dépôt"),
					ProofEmailHistory::CLOSED => s("Structure sans justificatifs"),
					ProofEmailHistory::NO_SENDER => s("Sans expéditeur"),
				];
				break;

		}

		return $d;

	}

}
?>
