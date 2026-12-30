<?php
namespace invoicing;

class OutgoingEvent extends OutgoingEventElement {

	public function canRead(): bool {
		return \structure\Structure::getConnected()->canObserveAccounting();
	}

	/**
	 * L'annulation d'un encaissement que la plateforme a reçu. Son règlement étant supprimé, elle n'en porte pas
	 * (`EventLib::uncashPayments()`). Le geste « Règlement reçu », retiré le 2026-12-10, n'en portait pas non plus : il
	 * déclarait le total de la facture, sans jour.
	 */
	public function isCashedCanceled(): bool {

		$this->expects(['statusCode']);

		if($this['statusCode'] !== InvoicingSetting::STATUS_CASHED or $this['payment']->notEmpty()) {
			return FALSE;
		}

		$reportedData = $this['options']['reported_data'] ?? [];

		return (
			array_sum(array_column($reportedData, 'amount')) < 0 or
			array_filter(array_column($reportedData, 'date')) !== []
		);

	}

	/**
	 * Cette approbation reste-t-elle à relire de la plateforme ? En file, elle est à envoyer ; partie, aucune des approbations
	 * enregistrées de la facture, `$cEvent`, ne la vaut ni ne la suit. L'identifiant rendu par la plateforme est le rang de
	 * l'événement (`Event::isAfter()`) ; sans lui, l'envoi est en cours ou son processus est mort, et il se compare par son
	 * heure de départ, à la tolérance de `OutgoingEventLib::getRecorded()`.
	 */
	public function isApprovalUnderway(\Collection $cEvent): bool {

		$this->expects(['status', 'superpdpEventId', 'lastTriedAt']);

		if(in_array($this['status'], [OutgoingEvent::WAITING, OutgoingEvent::FAILED], TRUE) or ($this['superpdpEventId'] === NULL and $this['lastTriedAt'] === NULL)) {
			return TRUE;
		}

		if($this['superpdpEventId'] !== NULL) {
			return ($cEvent->contains(fn(Event $eEvent) => $eEvent['partnerId'] >= $this['superpdpEventId']) === FALSE);
		}

		$from = date('Y-m-d H:i:s', strtotime($this['lastTriedAt']) - OutgoingEventLib::CLOCK_TOLERANCE);

		return ($cEvent->contains(fn(Event $eEvent) => $eEvent['createdAt'] >= $from) === FALSE);

	}

	/** Cet événement retire-t-il de l'argent à ce que la facture a encaissé, annulation ou remboursement ? */
	public function isCashedReduced(): bool {

		$this->expects(['options']);

		return (
			$this->isCashedCanceled() or
			array_sum(array_column($this['options']['reported_data'] ?? [], 'amount')) < 0
		);

	}

	/**
	 * Le jour dont se compte la date limite de déclaration. Une annulation porte le jour de l'encaissement qu'elle retire,
	 * souvent déjà déclaré à temps : elle se compte du jour où elle est née. C'est un choix, aucun texte lu ne le dit.
	 */
	public function getCashedDate(): string {

		$this->expects(['options', 'createdAt']);

		$dates = array_filter(array_column($this['options']['reported_data'] ?? [], 'date'));

		return ($this->isCashedCanceled() or $dates === []) ?
			substr($this['createdAt'], 0, 10) :
			min($dates);

	}

}
?>