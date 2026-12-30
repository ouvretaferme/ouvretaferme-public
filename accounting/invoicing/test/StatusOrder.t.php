<?php
namespace invoicing;

/**
 * Les statuts d'une facture électronique ont chacun une date de création, qui les présente dans l'ordre chronologique
 * même arrivés dans le désordre (XP Z12-014 annexe A V1.5, § 2.1.1). Le dernier statut est celui que la plateforme a
 * créé en dernier, puis le plus haut rang à date égale (`EventLib::getLastByInvoicing()`). Le suivi
 * (`InvoicingLib::getStatusSteps()`) montre chaque statut atteint à sa date, litige, suspension et reprise compris, et
 * aucune étape à venir qu'un statut postérieur a dépassée ni sous une facture close ou morte. Un refus, un rejet ou une
 * annulation, hors doublon, est terminal : il reste le dernier statut, et rien ne le suit dans le suivi. Le rejet pour
 * doublon d'une facture qui en est la première occurrence écarte un second envoi (`Event::getWithoutDuplicate()`) : il
 * n'est ni le dernier statut, ni une étape du suivi. La preuve est la réception ou la mise à disposition quand la facture a
 * un destinataire, le dépôt quand elle n'en a pas, avant ou après le rejet.
 *
 * Lancement : dev/test package=invoicing file=StatusOrder
 */
class StatusOrderTest extends \account\AccountingTest {

	/** Un partenaire qu'aucune connexion ne porte : la facture n'est lue que par ses statuts, jamais envoyée */
	const PARTNER = 999999998;

	/** Un statut arrivé après un autre, mais créé avant lui : la date l'emporte sur le rang. */
	public function testLastStatusFollowsDate(): void {

		$eInvoicing = $this->createInvoicing();

		$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_AVAILABLE, '2026-09-03 10:00:00');
		$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_RECEIVED, '2026-09-02 10:00:00');

		$this->assertEquals(InvoicingSetting::STATUS_AVAILABLE, EventLib::getLastByInvoicing($eInvoicing)['statusCode'], 'le dernier arrivé passe devant le dernier créé');

	}

	/** À date égale, le rang départage. */
	public function testSameDateFollowsRank(): void {

		$eInvoicing = $this->createInvoicing();

		$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_AVAILABLE, '2026-11-06 03:58:25');
		$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_RECEIVED, '2026-11-06 03:58:25');

		$this->assertEquals(InvoicingSetting::STATUS_AVAILABLE, EventLib::getLastByInvoicing($eInvoicing)['statusCode']);

	}

	/** Le cas vu sur une facture rejetée : ni dépôt ni réception à venir sous le rejet. */
	public function testClosedHasNothingToCome(): void {

		$steps = InvoicingLib::getStatusSteps($this->getInvoicing(Invoicing::OUT, [
			[InvoicingSetting::STATUS_API_UPLOADED, '2026-09-01 06:47:25'],
			[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-09-02 17:28:26'],
		]));

		$this->assertEquals([[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-09-02 17:28:26']], $this->read($steps));

	}

	/** Le cas vu sur une facture reçue par le client : le dépôt n'est plus à venir, l'encaissement l'est encore. */
	public function testReachedStepIsNotToCome(): void {

		$steps = InvoicingLib::getStatusSteps($this->getInvoicing(Invoicing::OUT, [
			[InvoicingSetting::STATUS_RECEIVED, '2026-11-06 03:58:25'],
			[InvoicingSetting::STATUS_AVAILABLE, '2026-11-06 03:58:25'],
		]));

		$this->assertEquals([
			[InvoicingSetting::STATUS_RECEIVED, '2026-11-06 03:58:25'],
			[InvoicingSetting::STATUS_AVAILABLE, '2026-11-06 03:58:25'],
			[InvoicingSetting::STATUS_CASHED, NULL],
		], $this->read($steps));

	}

	/** Le litige, la suspension et la reprise sont des étapes du suivi, à leur date. */
	public function testDisputeSuspendedCompletedAreSteps(): void {

		$steps = InvoicingLib::getStatusSteps($this->getInvoicing(Invoicing::IN, [
			[InvoicingSetting::STATUS_RECEIVED, '2026-10-01 09:00:00'],
			[InvoicingSetting::STATUS_DISPUTE, '2026-10-02 09:00:00'],
			[InvoicingSetting::STATUS_SUSPENDED, '2026-10-03 09:00:00'],
			[InvoicingSetting::STATUS_COMPLETED, '2026-10-04 09:00:00'],
		]));

		$this->assertEquals([
			[InvoicingSetting::STATUS_RECEIVED, '2026-10-01 09:00:00'],
			[InvoicingSetting::STATUS_DISPUTE, '2026-10-02 09:00:00'],
			[InvoicingSetting::STATUS_SUSPENDED, '2026-10-03 09:00:00'],
			[InvoicingSetting::STATUS_COMPLETED, '2026-10-04 09:00:00'],
			[InvoicingSetting::STATUS_CASHED, NULL],
		], $this->read($steps));

	}

	/** Deux statuts de clôture, vus en dev : l'encaissement déclaré puis le refus, chacun à sa date. */
	public function testTwoClosedStatusesFollowDate(): void {

		$steps = InvoicingLib::getStatusSteps($this->getInvoicing(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-10-05 14:41:43'],
			[InvoicingSetting::STATUS_AVAILABLE, '2026-10-05 21:59:36'],
			[InvoicingSetting::STATUS_CASHED, '2026-10-27 11:12:43'],
			[InvoicingSetting::STATUS_REFUSED, '2026-11-16 14:03:53'],
		]));

		$this->assertEquals([
			[InvoicingSetting::STATUS_SENT, '2026-10-05 14:41:43'],
			[InvoicingSetting::STATUS_AVAILABLE, '2026-10-05 21:59:36'],
			[InvoicingSetting::STATUS_CASHED, '2026-10-27 11:12:43'],
			[InvoicingSetting::STATUS_REFUSED, '2026-11-16 14:03:53'],
		], $this->read($steps));

	}

	/** Une facture tout juste déposée garde ses étapes à venir. */
	public function testSentKeepsStepsToCome(): void {

		$steps = InvoicingLib::getStatusSteps($this->getInvoicing(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-10-09 18:44:41'],
		]));

		$this->assertEquals([
			[InvoicingSetting::STATUS_SENT, '2026-10-09 18:44:41'],
			[InvoicingSetting::STATUS_RECEIVED, NULL],
			[InvoicingSetting::STATUS_CASHED, NULL],
		], $this->read($steps));

	}

	/** Réglée avant son dépôt puis rejetée, la facture n'attend plus aucun événement : aucun règlement reçu ne se déduit. */
	public function testPrepaidDeadHasNoCashedStep(): void {

		$eInvoicing = $this->getInvoicing(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-07-17 09:00:00'],
			[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-07-17 10:00:00'],
		]);
		$eInvoicing['amountDueForPayment'] = 0.0;

		$this->assertTrue($eInvoicing->isPrepaid(), 'la facture est réglée avant son dépôt');
		$this->assertEquals([
			[InvoicingSetting::STATUS_SENT, '2026-07-17 09:00:00'],
			[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-07-17 10:00:00'],
		], $this->read(InvoicingLib::getStatusSteps($eInvoicing)));

	}

	/** Réglée avant son dépôt et encore en cours, la facture garde son règlement, daté de la facture. */
	public function testPrepaidKeepsCashedStep(): void {

		$eInvoicing = $this->getInvoicing(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-07-17 09:00:00'],
		]);
		$eInvoicing['amountDueForPayment'] = 0.0;

		$this->assertEquals([
			[InvoicingSetting::STATUS_SENT, '2026-07-17 09:00:00'],
			[InvoicingSetting::STATUS_RECEIVED, NULL],
			[InvoicingSetting::STATUS_CASHED, '2026-09-01'],
		], $this->read(InvoicingLib::getStatusSteps($eInvoicing)));

	}

	/** Un refus est terminal : le statut créé après lui ne devient pas le dernier statut (XP Z12-014 annexe A V1.5, § 2.5). */
	public function testTerminalStaysLast(): void {

		$eInvoicing = $this->createInvoicing();

		$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_REFUSED, '2026-11-10 09:00:00');
		$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_APPROVED, '2026-11-12 09:00:00');

		$this->assertEquals(InvoicingSetting::STATUS_REFUSED, EventLib::getLastByInvoicing($eInvoicing)['statusCode'], 'le statut créé après le refus le remplace');

	}

	/** Un refus au motif « DOUBLON » ne ferme rien : la date départage. */
	public function testDuplicateIsNotTerminal(): void {

		$eInvoicing = $this->createInvoicing();

		$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_REFUSED, '2026-11-10 09:00:00', EventSetting::REASON_DUPLICATE);
		$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_APPROVED, '2026-11-12 09:00:00');

		$this->assertEquals(InvoicingSetting::STATUS_APPROVED, EventLib::getLastByInvoicing($eInvoicing)['statusCode']);

	}

	/**
	 * Le second envoi d'une facture déjà mise à disposition, rejeté pour unicité : le rejet ne devient pas le dernier
	 * statut de la facture, ni au moment où il arrive, ni quand un statut est créé après lui.
	 */
	public function testOwnDuplicateIsNotStatus(): void {

		foreach(InvoicingSetting::DUPLICATE_REASONS as $reason) {

			$eInvoicing = $this->createInvoicing();

			$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_RECEIVED, '2026-10-07 03:37:25');
			$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_AVAILABLE, '2026-10-07 03:37:26');
			$this->createEvent($eInvoicing, 3, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:30', $reason);

			$this->assertEquals(InvoicingSetting::STATUS_AVAILABLE, EventLib::getLastByInvoicing($eInvoicing)['statusCode'], $reason.' : le rejet du second envoi remplace la mise à disposition');

			$this->createEvent($eInvoicing, 4, InvoicingSetting::STATUS_PAYMENT_SENT, '2026-11-12 09:50:46');

			$this->assertEquals(InvoicingSetting::STATUS_PAYMENT_SENT, EventLib::getLastByInvoicing($eInvoicing)['statusCode'], $reason.' : le rejet du second envoi ferme la facture');

		}

	}

	/** La réception seule suffit : à la réception, une plateforme reçoit la facture ou la rejette. */
	public function testOwnDuplicateAfterReceived(): void {

		$eInvoicing = $this->createInvoicing();

		$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_RECEIVED, '2026-10-07 03:37:25');
		$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:30', EventSetting::REASON_REJ_UNI);

		$this->assertEquals(InvoicingSetting::STATUS_RECEIVED, EventLib::getLastByInvoicing($eInvoicing)['statusCode']);

	}

	/**
	 * Les motifs que la synchronisation cherche dans le compte rendu de la plateforme sont les constantes d'EventSetting
	 * (`SuperpdpSynchronizerLib::fillEventReason()`) : une constante qui n'est pas un code y lève un avertissement.
	 */
	public function testEventSettingHoldsCodes(): void {

		foreach(new \ReflectionClass(EventSetting::class)->getConstants() as $name => $value) {
			$this->assertTrue(is_string($value), $name.' n\'est pas un code');
		}

	}

	/** Le rejet du second envoi créé avant la réception du premier : ni le dernier statut, ni le suivi ne s'arrêtent. */
	public function testOwnDuplicateBeforeReceived(): void {

		$eInvoicing = $this->getInvoicing(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03'],
			[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-06 21:08:10', EventSetting::REASON_REJ_UNI],
			[InvoicingSetting::STATUS_RECEIVED, '2026-10-07 03:37:25'],
			[InvoicingSetting::STATUS_AVAILABLE, '2026-10-07 03:37:26'],
		]);

		$this->assertEquals(InvoicingSetting::STATUS_AVAILABLE, Event::getLast($eInvoicing['cEvent'], $eInvoicing->hasRecipient(), TRUE)['statusCode']);
		$this->assertEquals([
			[InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03'],
			[InvoicingSetting::STATUS_RECEIVED, '2026-10-07 03:37:25'],
			[InvoicingSetting::STATUS_AVAILABLE, '2026-10-07 03:37:26'],
			[InvoicingSetting::STATUS_CASHED, NULL],
		], $this->read(InvoicingLib::getStatusSteps($eInvoicing)));

	}

	/**
	 * Avec un destinataire, ni le dépôt ni l'encaissement ne prouvent une première occurrence : la plateforme de réception
	 * peut rejeter la transmission même qu'elle a déposée. Une nature de flux nulle ou inconnue compte comme un destinataire.
	 */
	public function testSentDoesNotProveWithRecipient(): void {

		// Une nature que la plateforme ajouterait à sa liste compte comme un destinataire
		foreach([NULL, InvoicingSetting::PROCESSING_RULE_B2B, 'OutOfScope'] as $processingRule) {

			$eInvoicing = $this->createInvoicing($processingRule);

			$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03');
			$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:30', EventSetting::REASON_REJ_UNI);

			$this->assertEquals(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, EventLib::getLastByInvoicing($eInvoicing)['statusCode'], ($processingRule ?? 'NULL').' : le dépôt prouve la première occurrence');

			$eInvoicing = $this->getInvoicing(Invoicing::OUT, [
				[InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03'],
				[InvoicingSetting::STATUS_SENT_BY_PLATFORM, '2026-10-06 21:08:05'],
				[InvoicingSetting::STATUS_CASHED, '2026-10-06 22:00:00'],
				[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:30', EventSetting::REASON_REJ_UNI],
			], $processingRule);

			$this->assertEquals(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, Event::getLast($eInvoicing['cEvent'], $eInvoicing->hasRecipient(), TRUE)['statusCode'], ($processingRule ?? 'NULL').' : l\'encaissement prouve la première occurrence');

		}

	}

	/**
	 * Sans destinataire, seule la plateforme d'émission rejette, et elle dépose ou rejette une transmission : le dépôt
	 * prouve la première occurrence, avant ou après le rejet. L'encaissement seul ne prouve rien.
	 */
	public function testSentProvesWithoutRecipient(): void {

		foreach([InvoicingSetting::PROCESSING_RULE_B2C, InvoicingSetting::PROCESSING_RULE_B2B_INT] as $processingRule) {

			$eInvoicing = $this->createInvoicing($processingRule);

			$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03');
			$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:30', EventSetting::REASON_REJ_UNI);

			$this->assertEquals(InvoicingSetting::STATUS_SENT, EventLib::getLastByInvoicing($eInvoicing)['statusCode'], $processingRule.' : le rejet du second envoi après le dépôt');

			$eInvoicing = $this->createInvoicing($processingRule);

			$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-06 21:08:00', EventSetting::REASON_REJ_UNI);
			$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03');

			$this->assertEquals(InvoicingSetting::STATUS_SENT, EventLib::getLastByInvoicing($eInvoicing)['statusCode'], $processingRule.' : le rejet du second envoi avant le dépôt');

			$eInvoicing = $this->getInvoicing(Invoicing::OUT, [
				[InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03'],
				[InvoicingSetting::STATUS_CASHED, '2026-10-06 22:00:00'],
				[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:30', EventSetting::REASON_REJ_UNI],
			], $processingRule);

			$this->assertEquals(InvoicingSetting::STATUS_CASHED, Event::getLast($eInvoicing['cEvent'], $eInvoicing->hasRecipient(), TRUE)['statusCode'], $processingRule.' : le rejet du second envoi après l\'encaissement');
			$this->assertEquals([
				[InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03'],
				[InvoicingSetting::STATUS_CASHED, '2026-10-06 22:00:00'],
			], $this->read(InvoicingLib::getStatusSteps($eInvoicing)), $processingRule.' : le suivi garde l\'encaissement');

			$eInvoicing = $this->getInvoicing(Invoicing::OUT, [
				[InvoicingSetting::STATUS_CASHED, '2026-10-06 22:00:00'],
				[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:30', EventSetting::REASON_REJ_UNI],
			], $processingRule);

			$this->assertEquals(InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, Event::getLast($eInvoicing['cEvent'], $eInvoicing->hasRecipient(), TRUE)['statusCode'], $processingRule.' : l\'encaissement prouve la première occurrence');

		}

	}

	/** Le client refuse pour doublon une facture qu'il a reçue : la réception ne prouve alors aucune première occurrence. */
	public function testRefusedDuplicateStaysAfterReception(): void {

		$eInvoicing = $this->createInvoicing();

		$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_AVAILABLE, '2026-10-07 03:37:26');
		$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_REFUSED, '2026-10-08 09:00:00', EventSetting::REASON_DUPLICATE);

		$this->assertEquals(InvoicingSetting::STATUS_REFUSED, EventLib::getLastByInvoicing($eInvoicing)['statusCode'], 'le refus du client disparaît');

	}

	/** Un rejet pour un autre motif ferme la facture, même mise à disposition et même suivi du rejet d'un second envoi. */
	public function testOtherRejectionStaysTerminal(): void {

		$eInvoicing = $this->createInvoicing();

		$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_AVAILABLE, '2026-10-07 03:37:26');
		$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:30', EventSetting::REASON_REJ_SEMAN);
		$this->createEvent($eInvoicing, 3, InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:40', EventSetting::REASON_REJ_UNI);
		$this->createEvent($eInvoicing, 4, InvoicingSetting::STATUS_PAYMENT_SENT, '2026-11-12 09:50:46');

		$this->assertEquals(EventSetting::REASON_REJ_SEMAN, EventLib::getLastByInvoicing($eInvoicing)['reason']);

	}

	/** Le rejet du second envoi reste dans l'historique, hors du suivi, qui garde ses étapes à venir. */
	public function testOwnDuplicateLeavesSteps(): void {

		$events = [
			[InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03'],
			[InvoicingSetting::STATUS_RECEIVED, '2026-10-07 03:37:25'],
			[InvoicingSetting::STATUS_AVAILABLE, '2026-10-07 03:37:26'],
			[InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, '2026-10-07 03:37:30', EventSetting::REASON_REJ_UNI],
			[InvoicingSetting::STATUS_PAYMENT_SENT, '2026-11-12 09:50:46'],
		];

		$eInvoicing = $this->getInvoicing(Invoicing::OUT, $events);

		$this->assertEquals([
			[InvoicingSetting::STATUS_SENT, '2026-10-06 21:08:03'],
			[InvoicingSetting::STATUS_RECEIVED, '2026-10-07 03:37:25'],
			[InvoicingSetting::STATUS_AVAILABLE, '2026-10-07 03:37:26'],
			[InvoicingSetting::STATUS_PAYMENT_SENT, '2026-11-12 09:50:46'],
			[InvoicingSetting::STATUS_CASHED, NULL],
		], $this->read(InvoicingLib::getStatusSteps($eInvoicing)));
		$this->assertEquals(5, $eInvoicing['cEvent']->count(), 'l\'historique perd le rejet du second envoi');

	}

	/**
	 * Un refus de même code créé après le statut terminal, au motif « DOUBLON », ne lui prend pas son motif : la facture
	 * reste refusée pour de bon, et non doublon écarté.
	 */
	public function testTerminalKeepsItsReason(): void {

		$eInvoicing = $this->createInvoicing();

		$this->createEvent($eInvoicing, 1, InvoicingSetting::STATUS_REFUSED, '2026-11-10 09:00:00', 'DEST_ERR');
		$this->createEvent($eInvoicing, 2, InvoicingSetting::STATUS_REFUSED, '2026-11-12 09:00:00', EventSetting::REASON_DUPLICATE);

		$eInvoicing['pdpStatus'] = InvoicingSetting::STATUS_REFUSED;
		$eInvoicing['seller'] = new \thirdParty\ThirdParty();

		$this->assertEquals('DEST_ERR', EventLib::getLastByInvoicing($eInvoicing)['reason']);
		$this->assertFalse(InvoicingLib::delegateDuplicate($eInvoicing)()['reason'], 'le refus créé après le terminal donne son motif DOUBLON');

		// Rangée comme `EventLib::delegateByInvoicing()` la rend à la fiche
		$cEvent = Event::model()
			->select(Event::getSelection())
			->whereInvoicing($eInvoicing)
			->sort(['createdAt' => SORT_DESC, 'partnerId' => SORT_DESC])
			->getCollection();
		$this->assertEquals('DEST_ERR', Event::getByStatus($cEvent, InvoicingSetting::STATUS_REFUSED)['reason'], 'l\'écran lit le motif du refus créé après le terminal');

	}

	/** Un encaissement créé après un refus reste dans l'historique, hors du suivi : la facture morte ne s'y dit pas encaissée. */
	public function testNothingFollowsTerminalInSteps(): void {

		$steps = InvoicingLib::getStatusSteps($this->getInvoicing(Invoicing::OUT, [
			[InvoicingSetting::STATUS_SENT, '2026-11-01 09:00:00'],
			[InvoicingSetting::STATUS_REFUSED, '2026-11-10 09:00:00'],
			[InvoicingSetting::STATUS_CASHED, '2026-11-12 09:00:00'],
		]));

		$this->assertEquals([
			[InvoicingSetting::STATUS_SENT, '2026-11-01 09:00:00'],
			[InvoicingSetting::STATUS_REFUSED, '2026-11-10 09:00:00'],
		], $this->read($steps));

	}

	/** Le statut et la date de chaque étape, dans l'ordre du suivi. */
	private function read(array $steps): array {

		return array_map(fn(array $step) => [$step['status'], $step['date']], $steps);

	}

	/**
	 * Une facture et ses événements construits à la main, `cEvent` du plus récent au plus ancien comme
	 * `EventLib::delegateByInvoicing()` le rend.
	 *
	 * @param list<array{0: string, 1: string, 2?: string}> $events Le statut, la date et le motif de chaque événement
	 */
	private function getInvoicing(string $direction, array $events, ?string $processingRule = NULL): Invoicing {

		$cEvent = new \Collection();

		// Le rang suit l'ordre de `$events`
		foreach(array_reverse($events, preserve_keys: TRUE) as $position => $event) {
			[$status, $createdAt] = $event;
			$cEvent[] = new Event(['partnerId' => $position + 1, 'statusCode' => $status, 'createdAt' => $createdAt, 'details' => [], 'reason' => $event[2] ?? NULL]);
		}

		// Sans numéro, la facture est seule à le porter (`InvoicingLib::isNumberFirst()`)
		return new Invoicing([
			'id' => NULL,
			'direction' => $direction,
			'number' => NULL,
			'processingRule' => $processingRule,
			'cEvent' => $cEvent,
			'pdpPaymentStatus' => NULL,
			'pdpPaidAt' => NULL,
			'date' => '2026-09-01',
			'priceIncludingVat' => 100.0,
			'amountDueForPayment' => 100.0,
		]);

	}

	private function createInvoicing(?string $processingRule = NULL): Invoicing {

		$eInvoicing = new Invoicing([
			'partnerId' => 980000000 + mt_rand(0, 9999999),
			'partner' => self::PARTNER,
			'direction' => Invoicing::OUT,
			'processingRule' => $processingRule,
			'profile' => Invoicing::FINAL,
			'number' => 'AI-ORDRE-'.mt_rand(100000, 999999),
			'type' => 380,
			'date' => \Clock::date(),
			'status' => Invoicing::SYNCHRONIZED,
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 100.0,
			'netPriceIncludingVat' => 100.0,
			'hasVat' => FALSE,
			'vat' => 0.0,
			'createdAt' => \Clock::datetime(),
		]);

		// Sans build() : la facture naît de la synchronisation de la plateforme, que le cas remplace ici
		InvoicingLib::create($eInvoicing);

		return $eInvoicing;

	}

	/** `$rank` est l'ordre d'arrivée chez la plateforme, `$createdAt` la date de création qu'elle donne au statut. */
	private function createEvent(Invoicing $eInvoicing, int $rank, string $statusCode, string $createdAt, ?string $reason = NULL): void {

		// Sans build() : un événement naît de la synchronisation de la plateforme, qui pose sa date telle quelle
		EventLib::create(new Event([
			'partnerId' => $eInvoicing['partnerId'] * 10 + $rank,
			'partner' => self::PARTNER,
			'invoicing' => $eInvoicing,
			'statusCode' => $statusCode,
			'statusText' => $statusCode,
			'reason' => $reason,
			'createdAt' => $createdAt,
		]));

	}

}
