<?php
namespace invoicing;

/**
 * File d'attente (outbox) des events sortants émis vers la PA.
 *
 * On persiste l'intention d'émission AVANT tout appel réseau : si l'envoi échoue, la ligne
 * reste en base et la file la rejoue. L'envoi initial reste synchrone (dispatch immédiat après
 * enqueue) pour garder l'UX actuelle ; l'outbox n'est qu'un filet. Un échec ne dit pas si la PA a enregistré
 * l'event : avant de le renvoyer, la file le lui demande (getRecorded()).
 *
 * Un event ABANDONED (MAX_ATTEMPTS atteint) n'est plus renvoyé mais reste signalé : bandeau sur la
 * facture et alerte d'intégrité. Quand l'abandon est légitime, on le passe à IGNORED : rien ne le
 * cible plus, ni l'envoi (dispatch/retryPending filtrent WAITING/FAILED) ni les deux signalements
 * (qui filtrent ABANDONED). Ce classement est automatique, cf. IGNORABLE_ERRORS.
 */
class OutgoingEventLib extends OutgoingEventCrud {

	const RETRY = 'invoicing.event-retry';

	// Nombre maximal de tentatives avant abandon définitif
	const MAX_ATTEMPTS = 6;

	// Backoff : délai (en minutes) avant la prochaine tentative, indexé par nombre de tentatives déjà faites
	const BACKOFF_MINUTES = [2, 5, 10, 30, 60, 120];

	/**
	 * Fragments de message d'erreur qui rendent un abandon légitime : l'event ne pourra jamais aboutir
	 * et son échec est sans conséquence, la facture étant déjà dans l'état visé côté PA. Un abandon
	 * dont la dernière erreur contient l'un d'eux part en IGNORED plutôt qu'en ABANDONED.
	 *
	 * Ces messages sont du texte libre renvoyé par la PA (`message` de la réponse) : la comparaison
	 * porte sur un fragment, pas sur la phrase entière, pour encaisser une reformulation partielle.
	 * Liste empirique, à compléter au fil des abandons constatés.
	 *
	 * ⚠️ Un 400 n'est pas ignorable pour autant : « La facture liée est en cours de traitement.
	 * Réessayer plus tard » revient sous le même code et finit par passer (constaté), d'où le retry
	 * systématique de reschedule(). N'ajouter ici qu'un message dont l'échec est définitif.
	 */
	const IGNORABLE_ERRORS = [
		'possède déjà un statut final', // fr:212 rejoué sur une facture déjà encaissée côté PA
	];

	/**
	 * Le motif d'un événement qui attend que la structure se reconnecte à la plateforme, retenu dans `lastError` : il
	 * attend sans tentative comptée et sans date, et la reconnexion le libère (`releaseWaitingConnection()`).
	 */
	const CONNECTION_MISSING = 'platform connection missing';

	/**
	 * Le motif du remboursement d'un acompte qui attend que l'encaissement de cet acompte soit parti, retenu dans
	 * `lastError` : il attend sans tentative comptée et sans date, et l'envoi de l'encaissement le libère
	 * (`releaseDepositRefund()`).
	 */
	const DEPOSIT_NOT_CASHED = 'deposit cashed event not sent';

	/** Délai, en minutes, avant de redemander un jeton à une plateforme qui n'a pas répondu, sans compter de tentative. */
	const CONNECTION_UNREACHABLE_MINUTES = 60;

	/** L'avance, en secondes, que notre horloge peut avoir sur celle de la plateforme quand un envoi s'y retrouve (`getRecorded()`). */
	const CLOCK_TOLERANCE = 60;

	/**
	 * L'événement prend le partenaire de sa facture, que l'appelant a vérifié être celui de la structure
	 * (`Invoicing::isFromConnectedPartner()`) : le lire sur la connexion en renouvellerait le jeton.
	 */
	public static function save(Invoicing $eInvoicing, string $status, array $options = [], ?string $attachmentHash = NULL, ?string $attachmentFilename = NULL, \payment\Payment $ePayment = new \payment\Payment()): OutgoingEvent {

		$eOutgoingEvent = new OutgoingEvent([
			'invoicing' => $eInvoicing,
			'partner' => $eInvoicing['partner'],
			'invoicingPartnerId' => $eInvoicing['partnerId'],
			'statusCode' => $status,
			'payment' => $ePayment,
			'options' => $options,
			'attachmentHash' => $attachmentHash,
			'attachmentFilename' => $attachmentFilename,
			'status' => OutgoingEvent::WAITING,
			'attempts' => 0,
			'createdAt' => new \Sql('NOW()'),
		]);

		OutgoingEvent::model()->insert($eOutgoingEvent);

		return $eOutgoingEvent;

	}

	public static function dispatch(OutgoingEvent $eOutgoingEvent, \structure\Structure $eStructure): bool {

		// Une tentative comptée depuis la lecture de l'événement est celle d'un autre processus : le suivant attend son
		// heure, et renvoyer ici se ferait sans demander à la plateforme ce qu'elle a déjà
		$locked = OutgoingEvent::model()
			->whereId($eOutgoingEvent['id'])
			->whereAttempts($eOutgoingEvent['attempts'])
			->whereStatus('IN', [OutgoingEvent::WAITING, OutgoingEvent::FAILED])
			->update(['status' => OutgoingEvent::SENDING, 'lastTriedAt' => new \Sql('NOW()')]);

		if($locked === 0) {
			return FALSE;
		}

		// Le règlement a pu être corrigé depuis la lecture de l'événement (`updateReportedData()`), et ne peut plus l'être ici
		$eOutgoingEvent['options'] = OutgoingEvent::model()
			->select(['options'])
			->whereId($eOutgoingEvent['id'])
			->get()['options'];

		$eInvoicing = InvoicingLib::getById($eOutgoingEvent['invoicing']);

		if($eInvoicing->empty()) {
			self::abandon($eOutgoingEvent, 'invoicing not found');
			return FALSE;
		}

		if(self::isCashedByBuyer($eOutgoingEvent, $eInvoicing)) {
			self::ignore($eOutgoingEvent, 'cashed event of a buyer');
			return FALSE;
		}

		// Un encaissement attendu en file ne déclare plus un règlement supprimé ou repassé non payé entre-temps (décidé le
		// 10/12) : la suppression d'un règlement pas encore déclaré n'annonce aucune annulation (`EventLib::uncashPayments()`)
		if($eOutgoingEvent['payment']->notEmpty()) {

			$ePayment = \payment\PaymentLib::getById($eOutgoingEvent['payment']);

			if($ePayment->empty() or $ePayment['status'] !== \payment\Payment::PAID) {
				self::ignore($eOutgoingEvent, 'payment no longer paid');
				return FALSE;
			}

			// La facture rejetée a laissé son règlement à une autre de la même vente (`InvoicingLib::afterCreate()`). La vente se
			// compare aussi : le remboursement d'un acompte se déclare sur l'acompte, et son règlement est sur l'avoir
			if(
				$eInvoicing['invoice']->notEmpty() and
				$eInvoicing['invoice']->is($ePayment['invoice']) and
				$eInvoicing->is($ePayment['invoicing']) === FALSE
			) {
				self::moveToInvoicing($eOutgoingEvent, $ePayment);
				return FALSE;
			}

			// Le remboursement d'un acompte ne se déclare qu'après son encaissement
			if(self::isDepositNotCashed($eOutgoingEvent, $ePayment)) {
				self::waitDeposit($eOutgoingEvent, $eStructure, $ePayment);
				return FALSE;
			}

		}

		// La connexion se juge avant l'envoi, sans compter de tentative : expirée, l'événement attend que la structure se
		// reconnecte ; une plateforme qui ne répond pas au renouvellement du jeton se redemande plus tard. Seul un échec de
		// l'envoi lui-même compte, jusqu'à l'abandon
		if(PlatformLib::exists()) {

			try {
				$connected = PlatformLib::isConnected();
			} catch(PlatformUnreachableException $e) {
				self::postpone($eOutgoingEvent, $eStructure, mb_substr($e->getMessage(), 0, 250));
				return FALSE;
			}

			if($connected === FALSE) {
				self::waitConnection($eOutgoingEvent);
				return FALSE;
			}

		}

		// Un envoi déjà tenté a pu arriver sans que sa réponse revienne (délai dépassé, erreur 500) : la plateforme le
		// garderait deux fois. Tant qu'elle ne dit pas ce qu'elle a, rien ne repart
		$recorded = NULL;

		if($eOutgoingEvent['attempts'] > 0) {

			try {
				$recorded = self::getRecorded($eOutgoingEvent);
			} catch(PlatformUnreachableException $e) {
				self::postpone($eOutgoingEvent, $eStructure, mb_substr($e->getMessage(), 0, 250));
				return FALSE;
			} catch(\Throwable $e) {
				// Une réponse refusée, illisible ou ambiguë compte, jusqu'à l'abandon qui la signale : elle peut ne jamais changer
				self::reschedule($eOutgoingEvent, $eStructure, mb_substr($e->getMessage(), 0, 250));
				return FALSE;
			}

		}

		try {

			$result = $recorded ?? PlatformLib::sendEvent(
				$eOutgoingEvent['invoicingPartnerId'],
				$eOutgoingEvent['statusCode'],
				$eOutgoingEvent['options'] ?? [],
				$eOutgoingEvent['attachmentHash'],
				$eOutgoingEvent['attachmentFilename']
			);

		} catch(PlatformMissingException $e) {

			// Aucun essai n'a eu lieu : l'event attend qu'une plateforme soit déclarée, sans compter de
			// tentative. Le message retenu dans lastError fait que l'alerte ne part qu'une fois par event.
			self::wait($eOutgoingEvent, $e->getMessage());
			return FALSE;

		} catch (\Throwable $e) {

			self::reschedule($eOutgoingEvent, $eStructure, mb_substr($e->getMessage(), 0, 250));
			return FALSE;

		}

		if($result['id'] !== NULL) {

			// Le statut en route se pose sur la facture avant que l'événement quitte la file : entre les deux
			// écritures, un geste qui relit la file et la facture sous verrou (`InvoicingLib::addEvent()`)
			// trouve l'un ou l'autre, jamais aucun des deux.
			PlatformLib::afterSendEvent($eInvoicing, $eOutgoingEvent['statusCode']);

			$eOutgoingEvent['status'] = OutgoingEvent::SENT;
			$eOutgoingEvent['superpdpEventId'] = $result['id'];
			$eOutgoingEvent['attempts'] = $eOutgoingEvent['attempts'] + 1;
			$eOutgoingEvent['lastError'] = NULL;
			$eOutgoingEvent['lastTriedAt'] = new \Sql('NOW()');
			$eOutgoingEvent['nextTryAt'] = NULL;

			self::update($eOutgoingEvent, ['status', 'superpdpEventId', 'attempts', 'lastError', 'lastTriedAt', 'nextTryAt']);

			if($eOutgoingEvent['payment']->notEmpty()) {

				// Relu en base : sur un event rejoué par la file, la propriété déléguée ne porte
				// que l'id, alors que PaymentLib::update() attend `closed`, `locked` et `method`.
				$ePayment = \payment\PaymentLib::getById($eOutgoingEvent['payment']);

				if($ePayment->notEmpty()) {
					$ePayment['partnerId'] = $eOutgoingEvent['superpdpEventId'];
					\payment\PaymentLib::update($ePayment, ['partnerId']);
				}

				self::releaseDepositRefund($eOutgoingEvent, $eStructure);

			}

			return TRUE;

		}

		$error = $result['message'] ?? ('http '.($result['httpCode'] ?? 'network'));

		// Tout échec est retenté jusqu'à MAX_ATTEMPTS puis abandonné : on ne cherche pas à distinguer
		// une erreur définitive d'une transitoire (ex. « facture liée en cours de traitement » renvoyée en 4xx).
		self::reschedule($eOutgoingEvent, $eStructure, $error);

		return FALSE;

	}

	/**
	 * L'encaissement en file d'un règlement passé à une autre facture électronique de la même vente : il se déclare sur elle,
	 * une seule fois, et ne part plus d'ici. Il n'est retiré de la file qu'après, pour qu'un arrêt entre les deux ne le perde
	 * pas. Quand elle ne l'accepte pas (rejetée à son tour, ou venue d'une autre connexion), l'événement est abandonné, donc
	 * signalé.
	 */
	private static function moveToInvoicing(OutgoingEvent $eOutgoingEvent, \payment\Payment $ePayment): void {

		$eInvoicing = InvoicingLib::getById($ePayment['invoicing']);

		if(self::isCashRequested($eInvoicing, $ePayment) === FALSE) {

			if($eInvoicing->acceptCashed() === FALSE) {
				self::abandon($eOutgoingEvent, 'payment moved to invoicing '.$eInvoicing['id'].', which does not accept it');
				return;
			}

			EventLib::addCashEventByPayment($ePayment, $eInvoicing, afterCommit: TRUE);

		}

		self::ignore($eOutgoingEvent, 'payment moved to another invoicing');

	}

	/**
	 * L'événement que la plateforme a enregistré d'un envoi précédent dont la réponse s'est perdue, NULL si elle n'en a
	 * pas. Elle ne décrit aucune clé d'idempotence sur ses événements : il se reconnaît à son statut et à son contenu,
	 * parmi ceux qu'elle a créés depuis la mise en file et qu'aucun autre envoi de la facture n'a reçus en réponse. Deux
	 * encaissements partiels du même montant gardent ainsi chacun le leur.
	 *
	 * @return ?array{id: int}
	 */
	private static function getRecorded(OutgoingEvent $eOutgoingEvent): ?array {

		$events = PlatformLib::getEvents($eOutgoingEvent['invoicingPartnerId']);

		// Lus après la plateforme : un autre envoi terminé entre-temps a déjà pris son événement
		$cOutgoingEventOther = OutgoingEvent::model()
			->select(['superpdpEventId', 'status', 'options'])
			->whereInvoicing($eOutgoingEvent['invoicing'])
			->whereStatusCode($eOutgoingEvent['statusCode'])
			->whereId('!=', $eOutgoingEvent['id'])
			->getCollection();

		$others = $cOutgoingEventOther->getColumn('superpdpEventId');

		$from = date('Y-m-d H:i:s', strtotime($eOutgoingEvent['createdAt']) - self::CLOCK_TOLERANCE);
		$content = self::getContent($eOutgoingEvent['options'] ?? []);

		foreach($events as $event) {

			if(
				$event['status'] === $eOutgoingEvent['statusCode'] and
				$event['createdAt'] >= $from and
				in_array($event['id'], $others, TRUE) === FALSE and
				self::getContent($event['details']) === $content
			) {

				// Un envoi égal resté SENDING peut être celui de cet événement, dont il n'a pas reçu l'identifiant. Même ancien,
				// laissé par un processus mort : le lui prendre tairait un des deux encaissements
				if($cOutgoingEventOther->contains(fn(OutgoingEvent $eOutgoingEventOther) => $eOutgoingEventOther['status'] === OutgoingEvent::SENDING and self::getContent($eOutgoingEventOther['options'] ?? []) === $content)) {
					throw new \Exception('event '.$event['id'].' may belong to another event being sent');
				}

				return ['id' => $event['id']];

			}

		}

		return NULL;

	}

	/**
	 * Ce qui distingue deux événements de même statut, sous une forme comparable : la plateforme rend les nombres en texte
	 * (« 305.320000 »), omet un taux nul et ajoute ses propres notes.
	 */
	private static function getContent(array $details): array {

		$reportedData = array_map(fn(array $data) => [
			$data['type_code'] ?? NULL,
			$data['currency_code'] ?? NULL,
			round((float)($data['amount'] ?? 0), 2),
			round((float)($data['value_percent'] ?? 0), 2),
			$data['date'] ?? NULL,
		], $details['reported_data'] ?? []);

		sort($reportedData);

		return [$details['reason'] ?? NULL, $reportedData];

	}

	public static function delegateByInvoicing(): OutgoingEventModel {

		return OutgoingEvent::model()
			->select(OutgoingEvent::getSelection())
			->whereStatus(OutgoingEvent::ABANDONED)
			->delegateCollection('invoicing', 'id');

	}

	/** Les événements d'une facture qui n'ont pas fini leur envoi (`Invoicing::isStatusUnderway()`). */
	public static function delegatePendingByInvoicing(): OutgoingEventModel {

		return self::wherePending(OutgoingEvent::model())
			->select(['id', 'statusCode', 'status'])
			->delegateCollection('invoicing', 'id');

	}

	/**
	 * Les mêmes, lus sous verrou dans la transaction de l'appelant : une lecture simple rendrait
	 * l'instantané de sa première lecture, d'avant l'événement qu'un geste posté en même temps vient
	 * de mettre en file.
	 */
	public static function getPendingByInvoicingForUpdate(Invoicing $eInvoicing): \Collection {

		return self::wherePending(OutgoingEvent::model())
			->select(['id', 'statusCode', 'status'])
			->whereInvoicing($eInvoicing)
			->option('for-update')
			->getCollection(index: 'id');

	}

	/** Les approbations d'une facture que la file garde, de la plus récente à la plus ancienne. */
	public static function getApprovalByInvoicing(Invoicing $eInvoicing): \Collection {

		return self::whereApproval(OutgoingEvent::model())
			->whereInvoicing($eInvoicing)
			->getCollection();

	}

	/** Celles de plusieurs factures, rangées par facture. */
	public static function getApprovalsByInvoicings(array $invoicingIds): \Collection {

		return self::whereApproval(OutgoingEvent::model())
			->whereInvoicing('IN', $invoicingIds)
			->getCollection(index: ['invoicing', NULL]);

	}

	/**
	 * Une approbation abandonnée n'a jamais été dite au fournisseur et ne compte pas. Un refus en file non plus : la facture
	 * n'est refusée qu'une fois le refus enregistré par la plateforme, et son statut le dit alors.
	 */
	private static function whereApproval(OutgoingEventModel $mOutgoingEvent): OutgoingEventModel {

		return $mOutgoingEvent
			->select(['id', 'invoicing', 'statusCode', 'status', 'superpdpEventId', 'lastTriedAt'])
			->whereStatusCode('IN', InvoicingSetting::APPROVAL_STATUSES)
			->whereStatus('IN', [OutgoingEvent::WAITING, OutgoingEvent::FAILED, OutgoingEvent::SENDING, OutgoingEvent::SENT])
			->sort(['id' => SORT_DESC]);

	}

	/**
	 * Le règlement porte-t-il déjà un événement en file, en cours d'envoi ou envoyé ? Lu sous verrou dans la transaction
	 * de l'appelant, comme `getPendingByInvoicingForUpdate()`.
	 */
	public static function existsByPaymentForUpdate(Invoicing $eInvoicing, \payment\Payment $ePayment): bool {

		return OutgoingEvent::model()
			->select('id')
			->whereInvoicing($eInvoicing)
			->wherePayment($ePayment)
			->whereStatus('IN', [OutgoingEvent::WAITING, OutgoingEvent::FAILED, OutgoingEvent::SENDING, OutgoingEvent::SENT])
			->option('for-update')
			->getCollection()
			->notEmpty();

	}

	/**
	 * Un règlement corrigé pendant que son encaissement attend se déclare au montant et au jour corrigés. Un envoi déjà
	 * tenté garde les siens : la plateforme a pu l'enregistrer sans que sa réponse revienne (`getRecorded()`).
	 */
	public static function updateReportedData(Invoicing $eInvoicing, \payment\Payment $ePayment, array $reportedData): void {

		$eOutgoingEvent = OutgoingEvent::model()
			->select(['id', 'options'])
			->whereInvoicing($eInvoicing)
			->wherePayment($ePayment)
			->whereStatus('IN', [OutgoingEvent::WAITING, OutgoingEvent::FAILED])
			->whereAttempts(0)
			->getForUpdate();

		if($eOutgoingEvent->empty()) {
			return;
		}

		$eOutgoingEvent['options'] = ['reported_data' => $reportedData] + ($eOutgoingEvent['options'] ?? []);

		self::update($eOutgoingEvent, ['options']);

	}

	/**
	 * L'encaissement du règlement a-t-il été demandé sur cette facture ? Envoyé, en file, abandonné ou refusé, il est dû ;
	 * retiré de la file parce que le règlement n'est plus payé, il ne l'est pas.
	 */
	public static function isCashRequested(Invoicing $eInvoicing, \payment\Payment $ePayment): bool {

		$ePayment->expects(['partnerId']);

		return (
			$ePayment['partnerId'] !== NULL or
			self::getCashedByPayment($eInvoicing, $ePayment)
				->contains(fn(OutgoingEvent $e) => $e['status'] !== OutgoingEvent::IGNORED or self::isIgnorable($e['lastError']))
		);

	}

	/** L'encaissement du règlement est-il arrivé sur cette facture ? La plateforme l'a reçu, ou dit l'avoir déjà. */
	private static function isCashSent(Invoicing $eInvoicing, \payment\Payment $ePayment): bool {

		$ePayment->expects(['partnerId']);

		return (
			$ePayment['partnerId'] !== NULL or
			self::getCashedByPayment($eInvoicing, $ePayment)
				->contains(fn(OutgoingEvent $e) => $e['status'] === OutgoingEvent::SENT or ($e['status'] === OutgoingEvent::IGNORED and self::isIgnorable($e['lastError'])))
		);

	}

	private static function getCashedByPayment(Invoicing $eInvoicing, \payment\Payment $ePayment): \Collection {

		return OutgoingEvent::model()
			->select(['id', 'status', 'lastError'])
			->whereInvoicing($eInvoicing)
			->wherePayment($ePayment)
			->whereStatusCode(InvoicingSetting::STATUS_CASHED)
			->getCollection();

	}

	/**
	 * La facture d'acompte que l'événement rembourse, vide pour tout autre événement, dont celui qu'un avoir d'acompte
	 * portait sur lui-même avant le 2026-12-21.
	 */
	private static function getDepositByRefund(OutgoingEvent $eOutgoingEvent, \payment\Payment $ePayment): \selling\Invoice {

		$eInvoiceDeposit = \selling\InvoiceLib::getDepositByRefund($ePayment);

		if($eInvoiceDeposit->empty() or $eInvoiceDeposit['invoicing']->is($eOutgoingEvent['invoicing']) === FALSE) {
			return new \selling\Invoice();
		}

		return $eInvoiceDeposit;

	}

	private static function isDepositRefund(OutgoingEvent $eOutgoingEvent): bool {

		if($eOutgoingEvent['payment']->empty()) {
			return FALSE;
		}

		$ePayment = \payment\PaymentLib::getById($eOutgoingEvent['payment']);

		return ($ePayment->notEmpty() and self::getDepositByRefund($eOutgoingEvent, $ePayment)->notEmpty());

	}

	private static function isDepositNotCashed(OutgoingEvent $eOutgoingEvent, \payment\Payment $ePayment): bool {

		$eInvoiceDeposit = self::getDepositByRefund($eOutgoingEvent, $ePayment);

		return (
			$eInvoiceDeposit->notEmpty() and
			self::isCashSent($eOutgoingEvent['invoicing'], $eInvoiceDeposit['depositPayment']) === FALSE
		);

	}

	private static function waitDeposit(OutgoingEvent $eOutgoingEvent, \structure\Structure $eStructure, \payment\Payment $ePayment): void {

		$eOutgoingEvent['status'] = OutgoingEvent::WAITING;
		$eOutgoingEvent['lastError'] = self::DEPOSIT_NOT_CASHED;
		$eOutgoingEvent['nextTryAt'] = NULL;

		self::update($eOutgoingEvent, ['status', 'lastError', 'nextTryAt']);

		// L'encaissement a pu partir entre la lecture et l'attente, sans trouver ce remboursement à libérer
		if(self::isDepositNotCashed($eOutgoingEvent, $ePayment) === FALSE) {
			self::releaseDepositRefund($eOutgoingEvent, $eStructure);
		}

	}

	/** L'encaissement d'un acompte est parti : le remboursement qui l'attendait sur la même facture part à son tour. */
	private static function releaseDepositRefund(OutgoingEvent $eOutgoingEvent, \structure\Structure $eStructure): void {

		$released = OutgoingEvent::model()
			->whereInvoicing($eOutgoingEvent['invoicing'])
			->whereStatus(OutgoingEvent::WAITING)
			->whereLastError(self::DEPOSIT_NOT_CASHED)
			->update(['lastError' => NULL]);

		if($released > 0) {
			\queue\QueueLib::push($eStructure['id'], self::RETRY, $eStructure['id']);
		}

	}

	/** L'événement attend la reconnexion de la structure, sans tentative comptée. */
	private static function waitConnection(OutgoingEvent $eOutgoingEvent): void {

		// Sans trigger_error() : une connexion expirée est un état de la structure, que la liste des ventes lui dit
		// (`getWaitingConnection()`), pas une erreur du logiciel
		$eOutgoingEvent['status'] = OutgoingEvent::WAITING;
		$eOutgoingEvent['lastError'] = self::CONNECTION_MISSING;
		$eOutgoingEvent['nextTryAt'] = NULL;

		self::update($eOutgoingEvent, ['status', 'lastError', 'nextTryAt']);

	}

	/**
	 * Un événement n'a pas fini son envoi s'il attend en file, s'il attend une nouvelle tentative, ou
	 * s'il est parti depuis moins de SENDING_DELAY. Au-delà, un événement resté SENDING a été laissé par
	 * un processus mort ou par un `afterSendEvent()` qui a levé : rien ne le reprend, et il ne ferme plus
	 * le geste de son statut, comme l'envoi d'une facture cesse d'être dit en cours passé le même délai
	 * (`InvoicingLib::fillSending()`). `dispatch()` date le départ dans `lastTriedAt`.
	 */
	private static function wherePending(OutgoingEventModel $mOutgoingEvent): OutgoingEventModel {

		return $mOutgoingEvent->or(
			fn() => $this->whereStatus('IN', [OutgoingEvent::WAITING, OutgoingEvent::FAILED]),
			fn() => $this
				->whereStatus(OutgoingEvent::SENDING)
				->whereLastTriedAt('>', new \Sql('NOW() - INTERVAL '.InvoicingSetting::SENDING_DELAY.' SECOND'))
		);

	}

	/**
	 * Revient au plus proche nextTryAt tant qu'il reste des events à rejouer, puis resynchronise pour
	 * rapatrier les events envoyés. Un event WAITING créé pendant le tour n'a pas de nextTryAt : il
	 * est dû tout de suite.
	 */
	public static function retryByTask(\queue\Task $eTask): void {

		$eStructure = \structure\StructureLib::getById($eTask['reference']);

		if($eStructure->empty()) {
			return;
		}

		// Sans plateforme, rien ne part : la tâche se reporterait sans fin sur des events qui attendent.
		if(PlatformLib::exists() === FALSE) {
			return;
		}

		\structure\StructureLib::connectDatabase($eStructure);

		// La file sert ses tâches depuis un processus d'une heure, dont le cache garderait le partenaire
		// qu'une reconnexion a invalidé depuis.
		PlatformLib::forget($eStructure);

		self::retryPending($eStructure);

		PlatformLib::synchronizeWithValidToken($eStructure);

		// Un événement qui attend la reconnexion ne fait pas revenir la tâche : la reconnexion la repose (`releaseWaitingConnection()`).
		// Le remboursement d'un acompte non plus : l'encaissement qu'il attend la repose (`releaseDepositRefund()`)
		$minutes = OutgoingEvent::model()
			->whereStatus('IN', [OutgoingEvent::WAITING, OutgoingEvent::FAILED])
			->where('attempts < '.self::MAX_ATTEMPTS)
			->where('(lastError IS NULL OR lastError NOT IN ('.OutgoingEvent::model()->format(self::CONNECTION_MISSING).', '.OutgoingEvent::model()->format(self::DEPOSIT_NOT_CASHED).'))')
			->getValue(new \Sql('CEIL(TIMESTAMPDIFF(SECOND, NOW(), MIN(IFNULL(nextTryAt, NOW()))) / 60)', 'int'));

		if($minutes !== NULL) {
			throw new \queue\TaskPostponed('events left to retry', max(1, $minutes));
		}

	}

	/**
	 * La connexion à la plateforme redevient valide, à la reconnexion comme au renouvellement du jeton : ce qui l'attendait
	 * n'attend plus que la file. Son motif s'efface sans attendre le passage de la tâche, les listes demanderaient sinon de
	 * se reconnecter à qui vient de le faire. Un événement qui ne la trouve pas à l'envoi le reprend (`waitConnection()`).
	 *
	 * Le jeton se renouvelle au milieu d'un envoi : un événement qu'une autre requête tient encore est sauté, et garde son
	 * motif jusqu'au passage de la tâche. L'attendre, à la lecture ou à l'écriture, laisserait celui qui part en `SENDING`,
	 * que rien ne reprend, si cette requête durait plus que l'attente admise par MySQL.
	 */
	public static function releaseWaitingConnection(\structure\Structure $eStructure): void {

		OutgoingEvent::model()->beginTransaction();

			$cOutgoingEvent = OutgoingEvent::model()
				->select('id')
				->whereStatus(OutgoingEvent::WAITING)
				->whereLastError(self::CONNECTION_MISSING)
				->option('for-update')
				->option('skip-locked')
				->getCollection();

			if($cOutgoingEvent->notEmpty()) {

				// Dès une dizaine d'événements, MySQL parcourt sinon la table entière et attend ceux que la lecture a sautés
				OutgoingEvent::model()
					->whereId('IN', $cOutgoingEvent)
					->option('index-force', ['id'])
					->update(['lastError' => NULL]);

			}

		OutgoingEvent::model()->commit();

		self::scheduleRetry($eStructure);

	}

	/**
	 * Pose la tâche qui rejoue la file de la structure connectée, s'il reste un événement à envoyer. Un événement mis en
	 * file sans connexion valide l'appelle aussi, et garde son motif.
	 */
	public static function scheduleRetry(\structure\Structure $eStructure): void {

		$waiting = OutgoingEvent::model()
			->whereStatus('IN', [OutgoingEvent::WAITING, OutgoingEvent::FAILED])
			->where('attempts < '.self::MAX_ATTEMPTS)
			->exists();

		if($waiting) {
			\queue\QueueLib::push($eStructure['id'], self::RETRY, $eStructure['id']);
		}

	}

	/**
	 * Ce qui attend en file que la structure se reconnecte à la plateforme, et la date limite pour le déclarer. L'attente
	 * dure jusqu'à la reconnexion, même passé la borne de report de la file : rien ne l'abandonne sans le dire.
	 *
	 * @return ?array{cashed: int, canceled: int, paymentSent: int, deadline: ?string, isLate: bool} NULL quand rien n'attend
	 */
	public static function getWaitingConnection(\structure\Structure $eStructure): ?array {

		return self::summarizeWaiting($eStructure, OutgoingEvent::model()
			->whereStatus(OutgoingEvent::WAITING)
			->whereLastError(self::CONNECTION_MISSING));

	}

	/**
	 * Ce qui attend en file une nouvelle tentative, après un envoi qui n'a pas abouti ou une plateforme qui n'a pas
	 * répondu (`reschedule()`, `postpone()`). La file le reporte sans fin tant que la plateforme ne répond pas, au-delà de
	 * la borne de report de ses tâches : il se compte pour ne jamais attendre sans que la structure le voie.
	 *
	 * @return ?array{cashed: int, canceled: int, paymentSent: int, deadline: ?string, isLate: bool} NULL quand rien n'attend
	 */
	public static function getRetrying(\structure\Structure $eStructure): ?array {

		return self::summarizeWaiting($eStructure, OutgoingEvent::model()
			->whereStatus(OutgoingEvent::FAILED));

	}

	/**
	 * Une date limite ne vaut que pour une facture émise à compter du 1er septembre 2027 : avant, une micro-entreprise ou
	 * une PME n'a aucune donnée de paiement à déclarer (article 26 de la loi n° 2022-1157, III, B, LEGIARTI000053546715).
	 * Le texte vise la date de la facture et non celle du règlement : une facture d'août 2027 payée en octobre n'en a pas,
	 * son annulation non plus. Ce qui attend se compte dans tous les cas, daté ou non.
	 */
	private static function summarizeWaiting(\structure\Structure $eStructure, OutgoingEventModel $mOutgoingEvent): ?array {

		$properties = ['id', 'invoicing' => ['date', 'direction', 'type'], 'statusCode', 'payment', 'options', 'createdAt'];

		$cOutgoingEvent = $mOutgoingEvent
			->select($properties)
			->whereStatusCode('IN', [InvoicingSetting::STATUS_CASHED, InvoicingSetting::STATUS_PAYMENT_SENT])
			->getCollection(index: 'id');

		if($cOutgoingEvent->empty()) {
			return NULL;
		}

		// Le remboursement d'un acompte dont l'encaissement attend attend avec lui
		$cOutgoingEvent->mergeCollection(OutgoingEvent::model()
			->select($properties)
			->whereInvoicing('IN', $cOutgoingEvent->getColumnCollection('invoicing')->getIds())
			->whereStatus(OutgoingEvent::WAITING)
			->whereLastError(self::DEPOSIT_NOT_CASHED)
			->getCollection(index: 'id'));

		// Un règlement supprimé ou repassé non payé ne se déclare plus (`dispatch()`). Lu à part : il vit en base commune
		$payments = array_filter($cOutgoingEvent->getColumnCollection('payment')->getIds());

		$cPayment = ($payments === []) ? new \Collection() : \payment\Payment::model()
			->select(['id'])
			->whereStructure($eStructure)
			->whereId('IN', $payments)
			->whereStatus(\payment\Payment::PAID)
			->getCollection(index: 'id');

		$waiting = ['cashed' => 0, 'canceled' => 0, 'paymentSent' => 0, 'deadline' => NULL, 'isLate' => FALSE];
		$dates = [];

		foreach($cOutgoingEvent as $eOutgoingEvent) {

			if($eOutgoingEvent['statusCode'] === InvoicingSetting::STATUS_PAYMENT_SENT) {
				$waiting['paymentSent']++;
				continue;
			}

			if(self::isCashedByBuyer($eOutgoingEvent, $eOutgoingEvent['invoicing'])) {
				continue;
			}

			if($eOutgoingEvent['payment']->notEmpty() and $cPayment->offsetExists($eOutgoingEvent['payment']['id']) === FALSE) {
				continue;
			}

			$waiting[$eOutgoingEvent->isCashedReduced() ? 'canceled' : 'cashed']++;

			// Une facture dont le contenu n'a pas encore été lu n'a pas de date : elle ne donne aucune date limite
			if($eOutgoingEvent['invoicing']['date'] >= \selling\SellingSetting::ELECTRONIC_ADDRESS_MANDATORY) {
				$dates[] = $eOutgoingEvent->getCashedDate();
			}

		}

		if($waiting['cashed'] + $waiting['canceled'] + $waiting['paymentSent'] === 0) {
			return NULL;
		}

		// La plus proche n'est pas toujours celle du plus ancien : au passage de la franchise au réel normal, un encaissement
		// de février se déclare avant celui de janvier
		$deadlines = ReportingLib::getDeadlines($eStructure, $dates);

		if($deadlines !== []) {
			$waiting['deadline'] = min($deadlines);
			$waiting['isLate'] = ($waiting['deadline'] < \Clock::date());
		}

		return $waiting;

	}

	/**
	 * L'encaissement d'un de ces règlements attend-il que la connexion à la plateforme revienne, expirée ou muette ? Un
	 * envoi que la plateforme a refusé, qui compte une tentative, n'attend pas la connexion.
	 */
	public static function isCashedWaitingConnection(\Collection $cPayment): bool {

		if($cPayment->empty()) {
			return FALSE;
		}

		return OutgoingEvent::model()
			->select(['id', 'invoicing' => ['direction', 'type'], 'statusCode'])
			->whereStatusCode(InvoicingSetting::STATUS_CASHED)
			->wherePayment('IN', $cPayment)
			->or(
				fn() => $this
					->whereStatus(OutgoingEvent::WAITING)
					->whereLastError(OutgoingEventLib::CONNECTION_MISSING),
				fn() => $this
					->whereStatus(OutgoingEvent::FAILED)
					->whereAttempts(0)
			)
			->getCollection()
			->contains(fn(OutgoingEvent $eOutgoingEvent) => self::isCashedByBuyer($eOutgoingEvent, $eOutgoingEvent['invoicing']) === FALSE);

	}

	/**
	 * La même question, pour les règlements que des rapprochements viennent de payer. Les opérations peuvent en porter
	 * d'autres, plus anciens, dont l'encaissement attend aussi : seuls comptent ceux des factures rapprochées.
	 *
	 * @param \Collection $cReconciliation Des rapprochements, ou les propositions dont ils viennent
	 */
	public static function isReconciliationWaitingConnection(\Collection $cReconciliation): bool {

		$cReconciliationInvoicing = $cReconciliation->find(fn(\bank\Reconciliation|\preaccounting\Suggestion $e) => $e['invoicing']->notEmpty());

		if($cReconciliationInvoicing->empty()) {
			return FALSE;
		}

		return self::isCashedWaitingConnection(\bank\Reconciliation::model()
			->select(['payment'])
			->whereCashflow('IN', $cReconciliationInvoicing->getColumnCollection('cashflow'))
			->whereInvoicing('IN', $cReconciliationInvoicing->getColumnCollection('invoicing'))
			->wherePayment('!=', NULL)
			->getColumn('payment'));

	}

	/**
	 * L'acheteur ne déclare aucun encaissement (`Invoicing::acceptCashed()`) : celui que son autofacture a
	 * déjà mis en file ne part plus, ni son annulation, et n'attend plus rien.
	 */
	private static function isCashedByBuyer(OutgoingEvent $eOutgoingEvent, Invoicing $eInvoicing): bool {
		return ($eOutgoingEvent['statusCode'] === InvoicingSetting::STATUS_CASHED and $eInvoicing->isBuyer());
	}

	/**
	 * Rejoue les events en attente dont l'heure de nouvelle tentative est passée, dans l'ordre où ils sont nés : un
	 * encaissement annulé puis reçu de nouveau pendant une coupure s'annule sur la plateforme avant de s'y redéclarer.
	 * L'ordre ne vaut que pour ce qui part au même passage : après un envoi qui échoue, un événement plus récent peut
	 * passer devant, et la somme reste juste.
	 */
	public static function retryPending(\structure\Structure $eStructure): void {

		$cOutgoingEvent = OutgoingEvent::model()
			->select(OutgoingEvent::getSelection())
			->whereStatus('IN', [OutgoingEvent::WAITING, OutgoingEvent::FAILED])
			->where('attempts < '.self::MAX_ATTEMPTS)
			->where('(nextTryAt IS NULL OR nextTryAt <= NOW())')
			->sort(['id' => SORT_ASC])
			->getCollection();

		foreach($cOutgoingEvent as $eOutgoingEvent) {

			if(self::dispatch($eOutgoingEvent, $eStructure)) {

				\securing\LogLib::createByValues(\securing\LogSetting::EVENT_INVOICING_EVENT_SENT, [
					'invoicing' => InvoicingLib::getById($eOutgoingEvent['invoicing']),
					'status' => $eOutgoingEvent['statusCode'],
					'level' => \securing\Log::SYSTEM,
				]);

			}

		}

	}

	private static function reschedule(OutgoingEvent $eOutgoingEvent, \structure\Structure $eStructure, ?string $error): void {

		$attempts = $eOutgoingEvent['attempts'] + 1;

		if($attempts >= self::MAX_ATTEMPTS) {

			self::abandon($eOutgoingEvent, $error);

			// Un encaissement que la plateforme dit déjà avoir libère le remboursement qui l'attendait
			if($eOutgoingEvent['status'] === OutgoingEvent::IGNORED) {
				self::releaseDepositRefund($eOutgoingEvent, $eStructure);
			}

			return;

		}

		$backoff = self::BACKOFF_MINUTES;
		$minutes = $backoff[$attempts - 1] ?? $backoff[count($backoff) - 1];

		$eOutgoingEvent['status'] = OutgoingEvent::FAILED;
		$eOutgoingEvent['attempts'] = $attempts;
		$eOutgoingEvent['lastError'] = $error;
		$eOutgoingEvent['lastTriedAt'] = new \Sql('NOW()');
		$eOutgoingEvent['nextTryAt'] = new \Sql('DATE_ADD(NOW(), INTERVAL '.(int)$minutes.' MINUTE)');

		self::update($eOutgoingEvent, ['status', 'attempts', 'lastError', 'lastTriedAt', 'nextTryAt']);

		\queue\QueueLib::push($eStructure['id'], self::RETRY, $eStructure['id']);

	}

	/**
	 * Reporte l'événement sans compter de tentative : la plateforme n'a pas répondu au renouvellement du jeton, ou n'a pas
	 * dit si elle avait déjà un envoi précédent, rien n'est parti. La file le reprend à l'heure dite, et la tâche se
	 * reporte avec lui, au plus la borne de la file (`QueueLib::DAYS`).
	 */
	private static function postpone(OutgoingEvent $eOutgoingEvent, \structure\Structure $eStructure, string $error): void {

		$eOutgoingEvent['status'] = OutgoingEvent::FAILED;
		$eOutgoingEvent['lastError'] = $error;
		$eOutgoingEvent['lastTriedAt'] = new \Sql('NOW()');
		$eOutgoingEvent['nextTryAt'] = new \Sql('DATE_ADD(NOW(), INTERVAL '.self::CONNECTION_UNREACHABLE_MINUTES.' MINUTE)');

		self::update($eOutgoingEvent, ['status', 'lastError', 'lastTriedAt', 'nextTryAt']);

		\queue\QueueLib::push($eStructure['id'], self::RETRY, $eStructure['id']);

	}

	private static function wait(OutgoingEvent $eOutgoingEvent, string $error): void {

		if($eOutgoingEvent['lastError'] !== $error) {
			trigger_error('Outgoing event '.$eOutgoingEvent['id'].' waits: '.$error);
		}

		$eOutgoingEvent['status'] = OutgoingEvent::WAITING;
		$eOutgoingEvent['lastError'] = $error;

		self::update($eOutgoingEvent, ['status', 'lastError']);

	}

	/** L'événement n'a plus lieu de partir : rien ne le renvoie ni ne le signale. */
	private static function ignore(OutgoingEvent $eOutgoingEvent, string $error): void {

		$eOutgoingEvent['status'] = OutgoingEvent::IGNORED;
		$eOutgoingEvent['lastError'] = $error;
		$eOutgoingEvent['nextTryAt'] = NULL;

		self::update($eOutgoingEvent, ['status', 'lastError', 'nextTryAt']);

	}

	/**
	 * L'annulation d'un encaissement et le remboursement d'un acompte restent signalés même quand la plateforme dit la
	 * facture soldée : elle garde l'encaissement sans avoir pris ce qui lui était retiré.
	 */
	private static function abandon(OutgoingEvent $eOutgoingEvent, ?string $error): void {

		$isIgnored = (
			self::isIgnorable($error) and
			$eOutgoingEvent->isCashedCanceled() === FALSE and
			self::isDepositRefund($eOutgoingEvent) === FALSE
		);

		$eOutgoingEvent['status'] = $isIgnored ? OutgoingEvent::IGNORED : OutgoingEvent::ABANDONED;
		$eOutgoingEvent['attempts'] = $eOutgoingEvent['attempts'] + 1;
		$eOutgoingEvent['lastError'] = $error;
		$eOutgoingEvent['lastTriedAt'] = new \Sql('NOW()');
		$eOutgoingEvent['nextTryAt'] = NULL;

		self::update($eOutgoingEvent, ['status', 'attempts', 'lastError', 'lastTriedAt', 'nextTryAt']);

	}

	/**
	 * L'erreur qui a mené à l'abandon fait-elle partie des échecs connus et sans conséquence ?
	 */
	private static function isIgnorable(?string $error): bool {

		if($error === NULL) {
			return FALSE;
		}

		foreach(self::IGNORABLE_ERRORS as $ignorableError) {

			if(mb_stripos($error, $ignorableError) !== FALSE) {
				return TRUE;
			}

		}

		return FALSE;

	}

}
