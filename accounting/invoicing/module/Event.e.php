<?php
namespace invoicing;

class Event extends EventElement {

	private const NOTE_PLACEHOLDERS = ['DESCRIPTION', 'TEXT'];

	public function canRead(): bool {
		return \structure\Structure::getConnected()->canObserveAccounting();
	}

	public function canWrite(): bool {
		return \structure\Structure::getConnected()->canManageAccounting();
	}

	public static function getSelection(): array {
		return parent::getSelection() + ['user' => ['id', 'firstName', 'lastName'],];
	}

	public function acceptDownloadAttachment(): bool {

		return $this['attachmentHash'] !== NULL and $this->canRead();

	}

	/**
	 * Les blocs que la plateforme a transmis, sans les motifs AFNOR que la synchronisation range à côté
	 * d'eux sous la clé `afnorReasons` (SuperpdpSynchronizer::fillEventReason()) : un bloc se reconnaît
	 * à sa clé entière. La plateforme pose ces blocs et rien ne garantit leur forme : un bloc qui n'est
	 * pas un tableau ne porte ni montant ni note, et s'écarte ici plutôt que de faire tomber chaque
	 * lecteur des blocs, l'écran comme l'API.
	 */
	public static function getBlocks(?array $details): array {

		return array_filter($details ?? [], fn($detail, $key) => (is_int($key) and is_array($detail)), ARRAY_FILTER_USE_BOTH);

	}

	/**
	 * Les notes d'un bloc. Celles des statuts de PARTY_NOTE_STATUSES sont écrites par une partie à la
	 * facture et se rendent entières. Les autres viennent du PPF, qui pose autant de messages que
	 * d'erreurs, un par ligne, et poursuit un énoncé sur des lignes indentées : seul un retour en début
	 * de ligne sépare deux messages. Le PPF pose aussi parfois l'intitulé de son modèle à la place du
	 * commentaire (rejet ADR_ERR du 25/09/2026), qui ne dit rien et ne se rend pas.
	 */
	public static function getNotes(string $status, array $detail): array {

		$notes = [];

		foreach($detail['notes'] ?? [] as $note) {

			foreach($note['contents'] ?? [] as $content) {

				if(empty($content['content'])) {
					continue;
				}

				if(in_array($status, InvoicingSetting::PARTY_NOTE_STATUSES)) {
					$notes[] = $content['content'];
				} else {
					array_push($notes, ...array_filter(
						array_map(trim(...), preg_split('/\R(?=\S)/', $content['content'])),
						fn($line) => ($line !== '' and in_array($line, self::NOTE_PLACEHOLDERS, TRUE) === FALSE)
					));
				}

			}

		}

		return $notes;

	}

	/** Les notes de tous les blocs d'un événement, à la suite. */
	public static function getEventNotes(string $status, ?array $details): array {

		$notes = [];

		foreach(self::getBlocks($details) as $detail) {
			array_push($notes, ...self::getNotes($status, $detail));
		}

		return $notes;

	}

	/**
	 * Un rejet ou un refus pour doublon (`InvoicingSetting::DUPLICATE_REASONS`) : la norme y voit une occurrence en doublon
	 * d'une facture déjà traitée (XP Z12-014 annexe A V1.5, § 2.1.1 et § 3.2.1.4). Seule règle du motif, que la facture
	 * complète par la recherche de sa première occurrence (`Invoicing::isDuplicateRejected()`).
	 */
	public static function isDuplicate(string $statusCode, ?string $reason): bool {

		return (
			in_array($statusCode, InvoicingSetting::DUPLICATE_STATUSES, TRUE) and
			in_array($reason, InvoicingSetting::DUPLICATE_REASONS, TRUE)
		);

	}

	/**
	 * Un statut qui ferme le cycle de vie de la facture (`InvoicingSetting::TERMINAL_STATUSES`), hors d'un doublon.
	 */
	public function isTerminal(): bool {

		$this->expects(['statusCode', 'reason']);

		return (
			in_array($this['statusCode'], InvoicingSetting::TERMINAL_STATUSES, TRUE) and
			self::isDuplicate($this['statusCode'], $this['reason']) === FALSE
		);

	}

	/**
	 * `$cEvent` sans les rejets pour doublon d'une facture qui est elle-même la première occurrence : le rejet vient alors
	 * d'un second envoi, qui se range sur la même facture, et le doublon s'écarte sans toucher la première occurrence
	 * (XP Z12-014 annexe A V1.5, § 3.2.1.4). Une même transmission est soit « Rejetée », soit « Déposée » à l'émission, soit
	 * « Rejetée », soit « Reçue » en réception (§ 2.1.1 et § 2.1.2) : le statut qui prouve qu'une transmission de la facture
	 * a passé tient lieu de preuve, qu'il soit créé avant ou après le rejet.
	 *
	 * - Avec un destinataire (`Invoicing::hasRecipient()`), c'est « Reçue » ou « Mise à disposition ». « Déposée » ne prouve
	 *   rien : la plateforme de réception peut rejeter pour doublon la transmission même qu'elle a déposée.
	 * - Sans destinataire, aucune plateforme de réception ne peut rejeter, et c'est « Déposée ».
	 *
	 * Les statuts suivants (fr:204 à fr:212) ne prouvent rien : l'encaissement, par exemple, est posé par le vendeur. Le refus
	 * pour doublon reste : le client le pose sur une facture qu'il a déjà reçue.
	 *
	 * Le rejet reste aussi quand une autre facture émise de la structure porte le même numéro et la précède dans l'année
	 * (`$isNumberFirst`, `InvoicingLib::isNumberFirst()`) : le doublon est alors la facture elle-même, et non un second
	 * envoi. L'écarter la ferait entrer en comptabilité à côté de la première, produit et TVA comptés deux fois.
	 */
	public static function getWithoutDuplicate(\Collection $cEvent, bool $hasRecipient, bool $isNumberFirst): \Collection {

		if($isNumberFirst === FALSE) {
			return $cEvent;
		}

		$proofs = $hasRecipient ?
			[InvoicingSetting::STATUS_RECEIVED, InvoicingSetting::STATUS_AVAILABLE] :
			[InvoicingSetting::STATUS_SENT];

		if($cEvent->contains(fn($e) => in_array($e['statusCode'], $proofs, TRUE)) === FALSE) {
			return $cEvent;
		}

		return $cEvent->find(fn($e) => (
			$e['statusCode'] !== InvoicingSetting::STATUS_REJECTED_BY_PLATFORM or
			self::isDuplicate($e['statusCode'], $e['reason']) === FALSE
		));

	}

	/**
	 * Le dernier statut parmi `$cEvent`, rangée du plus récent au plus ancien : le premier statut terminal créé quand il
	 * en existe un, que les statuts créés après lui ne remplacent pas (XP Z12-014 annexe A V1.5, § 2.1.1 et § 2.5), le
	 * plus récent sinon. Les statuts arrivent parfois dans le désordre : leur date de création les présente dans l'ordre
	 * chronologique (§ 2.1.1), le rang départageant deux statuts du même instant. Le rejet d'un second envoi n'est pas un
	 * statut de la facture (`getWithoutDuplicate()`).
	 */
	public static function getLast(\Collection $cEvent, bool $hasRecipient, bool $isNumberFirst): Event {

		$cEvent = self::getWithoutDuplicate($cEvent, $hasRecipient, $isNumberFirst);

		$eEventTerminal = self::getTerminal($cEvent);

		if($eEventTerminal->notEmpty()) {
			return $eEventTerminal;
		}

		return $cEvent->first() ?? new Event();

	}

	/**
	 * Le premier statut terminal créé parmi `$cEvent`, rangée du plus récent au plus ancien, vide sans statut terminal.
	 */
	public static function getTerminal(\Collection $cEvent): Event {

		$eEventTerminal = new Event();

		foreach($cEvent as $eEvent) {

			if($eEvent->isTerminal()) {
				$eEventTerminal = $eEvent;
			}

		}

		return $eEventTerminal;

	}

	/**
	 * L'événement qui porte le statut `$statusCode` de la facture, parmi `$cEvent` rangée du plus récent au plus ancien :
	 * le statut terminal (`getTerminal()`) quand il a ce code, sinon le plus récent de ce code. Un statut de même code créé
	 * après un statut terminal ne lui prend ni son motif ni ses détails. Un rejet pour doublon n'est jamais terminal : la
	 * question de sa première occurrence (`getWithoutDuplicate()`) ne change rien ici.
	 */
	public static function getByStatus(\Collection $cEvent, ?string $statusCode): Event {

		$eEventTerminal = self::getTerminal($cEvent);

		if($eEventTerminal->notEmpty() and $eEventTerminal['statusCode'] === $statusCode) {
			return $eEventTerminal;
		}

		return $cEvent->find(fn($e) => $e['statusCode'] === $statusCode, limit: 1, default: new Event());

	}

	/**
	 * Créé après `$eEvent` : par la date de création chez la plateforme, puis par le rang à date égale.
	 */
	public function isAfter(Event $eEvent): bool {

		$this->expects(['createdAt', 'partnerId']);

		return [$this['createdAt'], $this['partnerId']] > [$eEvent['createdAt'], $eEvent['partnerId']];

	}

	/**
	 * L'action que le motif AFNOR demande à l'émetteur. NOA dit qu'aucune n'est demandée, et vaut donc
	 * l'absence d'action.
	 */
	public static function getRequestedActionCode(?array $details): ?string {

		$requestedActionCode = $details['afnorReasons'][0]['requestedActionCode'] ?? NULL;

		if($requestedActionCode === EventSetting::REQUESTED_ACTION_NONE) {
			return NULL;
		}

		return $requestedActionCode;

	}

}
?>
