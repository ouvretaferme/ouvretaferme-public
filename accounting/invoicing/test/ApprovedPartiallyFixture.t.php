<?php
namespace invoicing;

/**
 * Le décor des tests d'une facture approuvée en partie (`ApprovedPartially`, `ApprovedPartiallyImport`,
 * `ApprovedPartiallyClosing`, `ApprovedPartiallyEntryBalance`, `ApprovedPartiallyVat`) : les événements que la plateforme
 * a rendus et ceux que la file garde.
 *
 * Abstraite, donc ignorée par `TestLib::run()`.
 */
abstract class ApprovedPartiallyFixtureTest extends \financialYear\EntryBalanceBookFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	/** Le rejet pour doublon d'un second envoi, et le refus pour doublon, avec leur motif. */
	const SECOND_REJECTED = [InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventSetting::REASON_REJ_UNI];
	const DUPLICATE_REFUSED = [InvoicingSetting::STATUS_REFUSED, EventSetting::REASON_DUPLICATE];

	/** Les suites de statuts qui gardent une facture reçue hors de la comptabilité. */
	const EXCLUDED = [
		'approuvée en partie' => [InvoicingSetting::STATUS_APPROVED_PARTIALLY],
		'approuvée en partie puis paiement transmis' => [InvoicingSetting::STATUS_APPROVED_PARTIALLY, InvoicingSetting::STATUS_PAYMENT_SENT],
		'approuvée en partie puis encaissée' => [InvoicingSetting::STATUS_APPROVED_PARTIALLY, InvoicingSetting::STATUS_CASHED],
		// Aucune de ces fins de vie ne ferme la facture (`Event::getLast()`)
		'approuvée en partie puis second envoi rejeté' => [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_APPROVED_PARTIALLY, self::SECOND_REJECTED],
		'approuvée en partie, second envoi rejeté, paiement transmis' => [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_APPROVED_PARTIALLY, self::SECOND_REJECTED, InvoicingSetting::STATUS_PAYMENT_SENT],
		'approuvée en partie, irrecevable, paiement transmis' => [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_APPROVED_PARTIALLY, InvoicingSetting::STATUS_INADMISSIBLE, InvoicingSetting::STATUS_PAYMENT_SENT],
		'approuvée en partie, refusée pour doublon, paiement transmis' => [InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_APPROVED_PARTIALLY, self::DUPLICATE_REFUSED, InvoicingSetting::STATUS_PAYMENT_SENT],
	];

	/** Ce que devient un refus mis en file après une approbation partielle : seul l'enregistré ferme la facture. */
	const REFUSALS = [
		'approuvée en partie puis refus en file' => OutgoingEvent::WAITING,
		'approuvée en partie puis refus enregistré' => OutgoingEvent::SENT,
		'approuvée en partie puis refus abandonné' => OutgoingEvent::ABANDONED,
	];

	/** Celles qui la laissent entrer pour son montant. */
	const INCLUDED = [
		'sans décision' => [],
		'approuvée en partie puis en entier' => [InvoicingSetting::STATUS_APPROVED_PARTIALLY, InvoicingSetting::STATUS_APPROVED],
	];

	/** Les suites qui laissent la facture morte, quoi qu'il arrive ensuite : elle suit la règle des mortes, que seul un rapprochement fait entrer. */
	protected static function getDeadCases(): array {

		$cases = [
			'approuvée en partie, refusée, paiement transmis' => [InvoicingSetting::STATUS_APPROVED_PARTIALLY, InvoicingSetting::STATUS_REFUSED, InvoicingSetting::STATUS_PAYMENT_SENT],
			'refusée puis approuvée en partie' => [InvoicingSetting::STATUS_REFUSED, InvoicingSetting::STATUS_APPROVED_PARTIALLY],
			'annulée puis approuvée en partie' => [InvoicingSetting::STATUS_CANCELED, InvoicingSetting::STATUS_APPROVED_PARTIALLY],
		];

		foreach(InvoicingSetting::DEAD_STATUSES as $statusCode) {
			$cases['approuvée en partie puis '.$statusCode] = [InvoicingSetting::STATUS_APPROVED_PARTIALLY, $statusCode];
		}

		return $cases;

	}

	/** Le rang et l'heure du dernier événement posé : un événement neuf suit toujours les précédents. */
	private int $rank = 0;

	/**
	 * Un événement relu de la plateforme, comme la synchronisation l'écrit : sans build(), aucun formulaire ne le saisit. Le
	 * statut de la facture suit, comme `updateInvoicePdpStatus()` le pose.
	 */
	protected function addEvent(Invoicing $eInvoicing, string $statusCode, array $properties = []): Event {

		$this->rank++;

		$eEvent = new Event($properties + [
			'partnerId' => $this->getRank($this->rank),
			'partner' => $eInvoicing['partner'],
			'invoicing' => $eInvoicing,
			'statusCode' => $statusCode,
			'statusText' => 'Statut '.$statusCode,
			'createdAt' => date('Y-m-d H:i:s', strtotime(\Clock::datetime()) + $this->rank),
		]);

		EventLib::create($eEvent);

		$eEventLast = EventLib::getLastByInvoicing(InvoicingLib::getById($eInvoicing['id']));

		Invoicing::model()->update($eInvoicing, ['pdpStatus' => $eEventLast['statusCode'], 'pdpStatusAt' => $eEventLast['createdAt']]);

		return $eEvent;

	}

	/** L'identifiant que la plateforme donne à un événement : ils se suivent dans l'ordre où elle les reçoit. */
	protected function getRank(int $rank): int {
		return 980000000 + $rank;
	}

	/** @param array $statusCodes Des statuts, ou des couples d'un statut et de son motif. */
	protected function addEvents(Invoicing $eInvoicing, array $statusCodes): Invoicing {

		foreach($statusCodes as $statusCode) {
			[$statusCode, $reason] = (array)$statusCode + [1 => NULL];
			$this->addEvent($eInvoicing, $statusCode, ['reason' => $reason]);
		}

		return $eInvoicing;

	}

	/** Un refus de `REFUSALS` après une approbation partielle ; envoyé, la plateforme l'a enregistré et rendu. */
	protected function addRefusal(Invoicing $eInvoicing, string $status): Invoicing {

		$this->addEvent($eInvoicing, InvoicingSetting::STATUS_APPROVED_PARTIALLY);

		$isRecorded = ($status === OutgoingEvent::SENT);
		$this->addOutgoing($eInvoicing, InvoicingSetting::STATUS_REFUSED, $status, ['superpdpEventId' => $isRecorded ? $this->getRank($this->rank + 1) : NULL]);

		if($isRecorded) {
			$this->addEvent($eInvoicing, InvoicingSetting::STATUS_REFUSED);
		}

		return $eInvoicing;

	}

	/**
	 * Une approbation ou un refus de la file, dans l'état où son envoi l'a laissée. Sans build() ni `OutgoingEventLib::save()`, qui ne
	 * pose qu'un événement en attente : le cas veut chaque état de l'envoi, sans joindre de plateforme.
	 */
	protected function addOutgoing(Invoicing $eInvoicing, string $statusCode, string $status, array $properties = []): OutgoingEvent {

		$eOutgoingEvent = new OutgoingEvent($properties + [
			'invoicing' => $eInvoicing,
			'partner' => $eInvoicing['partner'],
			'invoicingPartnerId' => $eInvoicing['partnerId'],
			'statusCode' => $statusCode,
			'payment' => new \payment\Payment(),
			'options' => [],
			'status' => $status,
			'attempts' => ($status === OutgoingEvent::WAITING) ? 0 : 1,
			'superpdpEventId' => NULL,
			'lastTriedAt' => ($status === OutgoingEvent::WAITING) ? NULL : \Clock::datetime(),
			'createdAt' => \Clock::datetime(),
		]);

		OutgoingEvent::model()->insert($eOutgoingEvent);

		return $eOutgoingEvent;

	}

	/**
	 * La facture électronique d'une vente, avec son acheteur : la synchronisation le pose, aucun formulaire ne le saisit, et
	 * le décor partagé n'en donne pas.
	 */
	protected function createInvoicingSale(\selling\Invoice $eInvoice): Invoicing {

		$eInvoicing = $this->createInvoicing($eInvoice);

		$eInvoicing['buyer'] = $this->getThirdParty();
		Invoicing::model()->select(['buyer'])->update($eInvoicing);

		return $eInvoicing;

	}

	/** La facture relue comme les pages la chargent avant `Invoicing::isApprovedPartially()`. */
	protected function read(Invoicing $eInvoicing): Invoicing {

		$eInvoicing = InvoicingLib::getById($eInvoicing['id']);
		InvoicingLib::fillApproval($eInvoicing);

		return $eInvoicing;

	}

	/** Les deux formes de la règle, et la négation de la première, qui se partagent les factures sans en perdre. */
	protected function assertApprovedPartially(bool $expected, Invoicing $eInvoicing, string $case): void {

		$ids = [$eInvoicing['id']];

		$this->assertEquals($expected ? $ids : [], InvoicingLib::whereApprovedPartially(new InvoicingModel())->whereId('IN', $ids)->getColumn('id'), $case.' : la requête');
		$this->assertEquals($expected ? [] : $ids, InvoicingLib::whereNotApprovedPartially(new InvoicingModel())->whereId('IN', $ids)->getColumn('id'), $case.' : sa négation');
		$this->assertEquals($expected, $this->read($eInvoicing)->isApprovedPartially(), $case.' : l\'élément');

	}

	/** Une empreinte de la forme de celles de l'import, propre à chaque facture (UNIQUE). */
	protected function getHash(): string {

		return substr(str_replace('.', '', uniqid('', TRUE)).'00000000', 0, 20);

	}

}
?>
