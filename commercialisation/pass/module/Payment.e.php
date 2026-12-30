<?php
namespace pass;

class Payment extends PaymentElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'structure' => \structure\StructureElement::getSelection(),
		];

	}

	public function canRead(): bool {

		$this->expects(['structure']);
		return $this['structure']->canSelling();

	}

	// Relancer une échéance écrit sur l'abonnement de l'abonné, comme le résilier
	public function canWrite(): bool {

		$this->expects(['structure']);
		return $this['structure']->canManage();

	}

	/**
	 * Le débit de l'échéance par la carte de l'abonnement, lu sous le verrou de l'abonnement (`PaymentLib::lockCard()`) :
	 * pas encore tenté, due ce matin ou la veille (`PaymentLib::getCardDebitLimit()`) et après l'accord du client, non
	 * réglée, sans e-mail parti qui dirait de la régler autrement, les précédentes réglées, sans lien de paiement actif sur
	 * la vente ou sa facture ni envoi qui y attend au TPE, que le client paierait aussi, et sur un abonnement réglé en
	 * plusieurs échéances (`Pass::isPaidOnce()`), en cours ou clos, que la structure n'a pas marqué « Ne sera pas payé »
	 * (`Pass::isNeverPaid()`), dont la carte n'est pas retirée. Une sélection faite avant un retrait ou avant cette marque
	 * ne passe donc pas.
	 */
	public function acceptCardDebit(): bool {

		$this->expects([
			'card', 'paid', 'dueAt', 'emailedAt', 'previousPaid', 'cardAmount', 'saleLinked', 'saleSent',
			'pass' => ['status', 'payments', 'cardExternalId', 'cardConsentAt', 'cardStoppedAt', 'offer' => ['paymentMode'], 'sale' => ['paymentStatus', 'invoice']]
		]);

		$ePass = $this['pass'];

		return (
			$this['card'] === NULL and
			$this['emailedAt'] === NULL and
			$this['paid'] === FALSE and
			$this['previousPaid'] and
			$this['cardAmount'] > 0.0 and
			$this['saleLinked'] === FALSE and
			$this['saleSent'] === FALSE and
			$this['dueAt'] <= \Clock::date() and
			\Clock::date() <= PaymentLib::getCardDebitLimit($this['dueAt']) and
			in_array($ePass['status'], [Pass::ACTIVE, Pass::CLOSED], TRUE) and
			$ePass->isNeverPaid() === FALSE and
			$ePass['offer']->isWallet() === FALSE and
			$ePass->isPaidOnce() === FALSE and
			$ePass['cardExternalId'] !== NULL and
			$ePass['cardStoppedAt'] === NULL and
			$this['dueAt'] >= substr($ePass['cardConsentAt'], 0, 10)
		);

	}

	/**
	 * La carte enregistrée sur l'abonnement débitera l'échéance, au jour que `PaymentLib::fillCardDebits()` lui a donné.
	 * Ce jour se calcule aussi sans carte, pour la page où le client en enregistre une
	 * (`SubscribeUi::getCardPayments()`) : la carte se lit donc ici.
	 */
	public function isCardDebitPlanned(): bool {

		$this->expects(['cardDebitAt', 'pass' => ['cardExternalId', 'cardStoppedAt']]);

		return (
			$this['cardDebitAt'] !== NULL and
			$this['pass']->hasCard()
		);

	}

	// Le débit de l'échéance est en cours ou prévu : l'écran le dit, avec son jour (`PassUi::getPaymentDebit()`)
	public function isCardDebited(): bool {

		$this->expects(['card']);

		return (
			$this['card'] === Payment::PROCESSING or
			$this->isCardDebitPlanned()
		);

	}

	/**
	 * La carte tient l'échéance, qui n'est alors ni à régler ni en retard : elle la débitera, la débite, attend la réponse
	 * du prestataire, ou la prendra une fois connue la réponse d'un débit précédent (`cardRetained`,
	 * `PaymentLib::fillCardDebits()`). Un débit refusé la rend au client aussitôt.
	 */
	public function isCardHeld(): bool {

		$this->expects(['card', 'cardRetained']);

		return (
			$this->isCardDebitPlanned() or
			$this->isCardAwaited() or
			$this['cardRetained']
		);

	}

	// Due à ce jour, l'échéance du jour comprise, et que la carte ne tient pas : ce que compte le reste dû
	// (`PaymentLib::fillLate()`, `Pass::getOwedToDate()`)
	public function isOwed(): bool {

		$this->expects(['paid', 'dueAt']);

		return (
			$this['paid'] === FALSE and
			$this['dueAt'] <= \Clock::date() and
			$this->isCardHeld() === FALSE
		);

	}

	// Un débit parti dont l'issue n'est pas connue : en cours, ou resté sans réponse du prestataire
	public function isCardAwaited(): bool {

		$this->expects(['card']);
		return in_array($this['card'], [Payment::PROCESSING, Payment::UNKNOWN], TRUE);

	}

	/**
	 * Réglée, pour qui lit l'échéancier. `paid` dit seulement qu'il ne lui manque rien, et c'est vrai aussi d'une échéance
	 * ramenée à rien, qui ne reste dans l'échéancier que pour un débit dont l'issue n'est pas connue : ni réglée ni à régler.
	 */
	public function isSettled(): bool {

		$this->expects(['paid', 'amount']);

		return (
			$this['paid'] and (
				$this['amount'] > 0.0 or
				$this->isCardAwaited() === FALSE
			)
		);

	}

	// Le débit resté sans réponse du prestataire a pu aboutir : l'échéance ne se fait pas régler autrement, ni par une relance
	public function isCardUnconfirmed(): bool {

		$this->expects(['paid', 'card']);

		return (
			$this['paid'] === FALSE and
			$this['card'] === Payment::UNKNOWN
		);

	}

	/**
	 * Le débit que la structure vérifie chez le prestataire, « Débit à confirmer » sur la fiche, dans les listes et dans la
	 * vue de la console : resté sans réponse, ou encore en cours un autre jour que celui où il est parti (`cardAt`). C'est
	 * ce que lit la structure : la carte tient l'échéance comme avant (`isCardHeld()`), et le client garde ses mots.
	 */
	public function isCardToConfirm(): bool {

		$this->expects(['card', 'cardAt']);

		return (
			$this->isSettled() === FALSE and (
				$this['card'] === Payment::UNKNOWN or
				($this['card'] === Payment::PROCESSING and substr($this['cardAt'], 0, 10) < \Clock::date())
			)
		);

	}

	/**
	 * La somme demandée à la carte par un débit dont l'issue n'est pas connue, ce qui manquait à l'échéance
	 * (`PaymentLib::lockCard()`). Un remboursement ramène l'échéance à rien en mémoire seulement, et la base garde alors
	 * cette somme (`amountWritten`, `PaymentLib::applyTruncation()`). NULL quand la résiliation l'y a remplacée par zéro
	 * (`PaymentLib::truncate()`) : rien ne la dit plus.
	 */
	public function getCardAmount(): ?float {

		$this->expects(['missing']);

		if($this['missing'] > 0.0) {
			return $this['missing'];
		}

		$amountWritten = $this['amountWritten'] ?? 0.0;

		return ($amountWritten > 0.0) ? $amountWritten : NULL;

	}

	/**
	 * L'accord du client vaut pour les montants qu'il a vus : tant qu'une carte est enregistrée sur l'abonnement, une
	 * échéance ne monte pas et aucune ne s'ajoute (code monétaire et financier, art. L133-25). Une baisse passe, le débit ne dépassant jamais
	 * l'échéance.
	 */
	public function acceptUpdateAmount(): bool {

		$this->expects(['amount', 'amountBefore', 'pass' => ['cardExternalId', 'cardStoppedAt']]);

		return (
			$this['pass']['cardExternalId'] === NULL or
			$this['pass']['cardStoppedAt'] !== NULL or
			$this['amount'] <= $this['amountBefore']
		);

	}

	/**
	 * Relancer l'échéance, quand elle attend une relance et que la carte du client ne la tient pas (`isCardHeld()`) : une
	 * relance lui dirait de régler une échéance que la carte débite ou a peut-être déjà débitée. Un abonnement marqué « Ne
	 * sera pas payé » ne se relance pas non plus, et sa carte ne lui donne plus aucun jour de débit : la relance se ferme
	 * donc ici. Dès que l'abonnement a sa facture, même en attente de génération, c'est elle qui se relance
	 * (`\selling\Invoice::getPendingReminder()`) : les deux relances réclameraient au client la même somme.
	 */
	public function acceptRemind(): bool {

		$this->expects(['pass' => ['sale' => ['invoice']]]);

		return (
			$this['pass']['sale']['invoice']->empty() and
			$this['pass']->isNeverPaid() === FALSE and
			$this->isCardHeld() === FALSE and
			$this->getPendingReminder() !== NULL
		);

	}

	/**
	 * La relance qu'attend l'échéance, `\selling\Invoice::REMINDER_FIRST` ou `REMINDER_SECOND`, ou `NULL`, sur la règle
	 * des relances de facture (`\selling\Invoice::getPendingReminder()`) : la 1re dès le lendemain de l'échéance, la 2e
	 * quand le délai des réglages des ventes est passé depuis la 1re, jamais si ce délai est vide. Lue sur une échéance
	 * passée par `PaymentLib::fill()`, qui dit si elle est réglée et lui donne son abonnement.
	 */
	public function getPendingReminder(): ?string {

		$this->expects(['paid', 'dueAt', 'remindedAt', 'secondRemindedAt', 'pass' => ['status', 'structure']]);

		if(
			$this['paid'] or
			$this['dueAt'] >= \Clock::date() or
			$this['pass']['status'] === Pass::CANCELED
		) {
			return NULL;
		}

		if($this['remindedAt'] === NULL) {
			return \selling\Invoice::REMINDER_FIRST;
		}

		$days = $this['pass']['structure']->conf(\selling\Configuration::class)['invoiceSecondReminderDays'];

		if(
			$days !== NULL and
			$this['secondRemindedAt'] === NULL and
			$this['remindedAt'] <= \selling\InvoiceLib::getSecondReminderDay($days)
		) {
			return \selling\Invoice::REMINDER_SECOND;
		}

		return NULL;

	}

}
?>
