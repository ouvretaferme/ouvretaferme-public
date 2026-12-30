<?php
namespace proof;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * La trace des e-mails reçus (`company\ProofEmailHistory`), avec leur expéditeur et leur note de spam : chaque e-mail
 * que la réception écarte sans écrire de ligne dans une structure, avec son motif, et ceux qu'elle accepte. Un rejeu
 * de Brevo n'écrit pas deux fois, une valeur hors de la table ne fait pas échouer la réception, la journée plafonne les
 * refus, et la passe horaire retire ce qui a plus de trois mois.
 *
 * Au-dessus de la note de spam, seul un inconnu est écarté : une personne de l'équipe, qu'elle puisse déposer ou non, et
 * une adresse dont la structure garde un justificatif reçu par e-mail suivent le chemin ordinaire, plafond du jour et
 * adresse expirée compris.
 *
 * La table est en base commune, que la transaction du test couvre aussi.
 *
 * Lancement : dev/test package=proof file=EmailDiscarded
 */
class EmailDiscardedTest extends EmailFixtureTest {

	use \structure\StructureConnectionFixture;

	/** La note d'un e-mail qu'un membre transférait et que la réception écartait, le 2026-12-22. */
	const SPAM_SCORE = 6.2;

	/** Plus d'un an après `NOW` : l'adresse du décor a expiré. */
	const DATE_EXPIRED = '2027-11-02 09:00:00';

	public function testAnUnknownCodeIsTracedWithoutStructure(): void {

		$recipient = 'Exemple-zzzzzzzz@'.mb_strtoupper(ProofSetting::EMAIL_DOMAIN);

		$payload = $this->getPayload('email-attachment', [
			'Recipients' => ['camille.copie@example.org', $recipient, 'autre-yyyyyyyy@'.ProofSetting::EMAIL_DOMAIN],
			'SpamScore' => 1.5,
		]);

		$this->assertEquals([], $this->receive($payload), 'rien n\'est traité');

		$cProofEmailHistory = $this->getTraces($payload);

		$this->assertEquals(1, $cProofEmailHistory->count(), 'une seule trace pour l\'e-mail, quel que soit le nombre d\'adresses inventées');

		$eProofEmailHistory = $cProofEmailHistory->first();

		$this->assertEquals(
			[\company\ProofEmailHistory::UNKNOWN_ADDRESS, mb_strtolower($recipient), 'camille@example.org', 1.5, TRUE, TRUE],
			[$eProofEmailHistory['reason'], $eProofEmailHistory['recipient'], $eProofEmailHistory['fromEmail'], $eProofEmailHistory['spamScore'], $eProofEmailHistory['structure']->empty(), $eProofEmailHistory['proofAddress']->empty()],
			'le premier destinataire du domaine, jamais celui en copie hors du domaine, et aucune structure'
		);

	}

	public function testAnEmailWithoutDepositAddressKeepsNoRecipient(): void {

		$payload = $this->getPayload('email-attachment', ['Recipients' => ['camille.copie@example.org']]);

		$this->receive($payload);

		$eProofEmailHistory = $this->getTraces($payload)->first();

		$this->assertEquals(
			[\company\ProofEmailHistory::NO_RECIPIENT, NULL],
			[$eProofEmailHistory['reason'], $eProofEmailHistory['recipient']],
			'l\'adresse d\'un tiers hors du domaine n\'est pas gardée'
		);

	}

	public function testASpamIsTracedOnItsAddress(): void {

		$payload = $this->getPayload('email-attachment', ['SpamScore' => ProofSetting::EMAIL_SPAM_SCORE + 0.1]);

		$this->assertEquals([], $this->receive($payload), 'rien n\'est traité');

		$eProofEmailHistory = $this->getTraces($payload)->first();

		$this->assertEquals(
			[\company\ProofEmailHistory::SPAM, $this->eProofAddress['id'], $this->getStructureFull()['id'], NULL, 'camille@example.org', ProofSetting::EMAIL_SPAM_SCORE + 0.1],
			[$eProofEmailHistory['reason'], $eProofEmailHistory['proofAddress']['id'], $eProofEmailHistory['structure']['id'], $eProofEmailHistory['recipient'], $eProofEmailHistory['fromEmail'], $eProofEmailHistory['spamScore']],
			'l\'adresse connue en référence, jamais son texte qui porte le code'
		);

		$this->receive($payload);

		$this->assertEquals(1, $this->getTraces($payload)->count(), 'Brevo rejoue l\'appel : pas de seconde trace');

	}

	public function testASpamOfADepositorIsImported(): void {

		$eUser = $this->createMember(\structure\Role::DENIED);

		$payload = $this->getSpam($eUser['email']);

		$this->assertImported($payload, $eUser, 'un membre qui dépose');

		$this->assertEquals([], $this->receive($payload), 'Brevo rejoue l\'appel : rien n\'est traité');
		$this->assertEquals(1, $this->getTraces($payload)->count(), 'ni tracé une seconde fois');

	}

	/** Il est de l'équipe : son e-mail est importé, au nom de personne, et la réponse ne lui donne que des nombres. */
	public function testASpamOfAMemberWhoCannotDepositIsImported(): void {

		$eUser = $this->createMember(\structure\Role::DENIED, accountingProof: FALSE);

		$eEmail = $this->assertImported($this->getSpam($eUser['email']), new \user\User(), 'un membre qui ne dépose pas');

		if($eEmail->empty()) {
			return;
		}

		$eProof = $eEmail['cProof']->first();
		$titles = [];

		foreach([[$eEmail['eUserDepositor'], FALSE], [$eUser, TRUE]] as [$eUserDepositor, $expected]) {

			$eEmail['eUserDepositor'] = $eUserDepositor;

			[$title, $text, $html] = new MailUi()->getReply($eEmail);

			$titles[] = $title;

			$who = $expected ? 'contrôle du contrôle, un déposant' : 'un membre qui ne dépose pas';

			foreach([
				'l\'objet de l\'e-mail' => $eEmail['subject'],
				'le nom du fichier' => $eProof['fileName'],
				'le lien vers la fiche' => ProofUi::urlMineProof($eProof, $this->eStructure),
			] as $what => $value) {
				$this->assertEquals($expected, str_contains($text.$html, $value), $who.' : '.$what);
			}

		}

		$this->assertEquals($titles[1], $titles[0], 'le titre, qui porte les nombres, est le même');

	}

	public function testASpamOfAPersonOutsideTheTeamIsDiscarded(): void {

		foreach([
			['status', \structure\Member::OUT, 'un membre sorti'],
			['structureStatus', \structure\Member::CLOSED, 'une adhésion fermée'],
			['structure', new \structure\Structure(['id' => \structure\FixtureLib::F2]), 'un membre d\'une autre structure'],
		] as [$property, $value, $what]) {

			$eUser = $this->createMember(\structure\Role::DENIED);

			$this->assertTrue(\structure\MemberLib::isActiveByEmail($eUser['email'], $this->eStructure), 'contrôle du décor : il était de l\'équipe');

			// Hors MemberLib : seul compte ici l'état de l'adhésion, sans ce que sa fermeture ou un départ écrivent ailleurs
			\structure\Member::model()
				->whereUser($eUser)
				->whereStructure($this->eStructure)
				->update([$property => $value]);

			$this->assertDiscarded($this->getSpam($eUser['email']), $what);

		}

		$this->assertDiscarded($this->getSpam($this->createMember(\structure\Role::DENIED, fqn: 'ghost')['email']), 'un rôle fantôme');

	}

	public function testASpamOfAnAcceptedAddressIsImported(): void {

		$from = 'Factures@fournisseur.example.org';

		$this->assertDiscarded($this->getSpam($from), 'une adresse jamais vue');

		$this->assertEquals([[NULL, 1]], $this->receiveFrom($from), 'contrôle du décor : sous la note, son e-mail est importé');

		$this->assertImported($this->getSpam('factures@Fournisseur.example.org'), new \user\User(), 'une adresse dont la structure garde un justificatif, sans égard à la casse');

		$this->assertDiscarded($this->getSpam('facturés@fournisseur.example.org'), 'une adresse voisine, à un accent près');

	}

	/** Un inconnu laisse une ligne dans la structure sans rien importer : elle ne le fait pas connaître. */
	public function testAnEmailWithoutProofDoesNotMakeItsSenderKnown(): void {

		$this->assertEquals([[EmailLib::EMPTY, 0]], $this->receiveFrom('vide@example.org', 'email-text', ['RawTextBody' => "  \n", 'RawHtmlBody' => '<div> </div>']), 'contrôle du décor : ni fichier ni texte');
		$this->assertDiscarded($this->getSpam('vide@example.org'), 'un premier e-mail vide');

		$this->fillDay();

		$this->assertEquals([[EmailLib::LIMIT, 0]], $this->receiveFrom('plafond@example.org'), 'contrôle du décor : le plafond du jour est atteint');

		$this->setClock('2026-10-28 09:00:00');

		$this->assertDiscarded($this->getSpam('plafond@example.org'), 'un premier e-mail au-delà du plafond');

		$this->setClock(self::DATE_EXPIRED);

		$this->assertEquals([[EmailLib::EXPIRED, 0]], $this->receiveFrom('expiree@example.org'), 'contrôle du décor : l\'adresse a expiré');

		$this->eProofAddress = \company\ProofAddressLib::getCurrent($this->getStructureFull());

		$this->assertFalse($this->eProofAddress->isExpired(), 'contrôle du décor : la suivante est en vigueur');
		$this->assertDiscarded($this->getSpam('expiree@example.org'), 'un premier e-mail à une adresse expirée');

	}

	public function testATrashedProofDoesNotMakeItsSenderKnown(): void {

		$from = 'corbeille@example.org';

		$this->assertEquals([[NULL, 1]], $this->receiveFrom($from), 'contrôle du décor : son e-mail est importé');

		$eProof = Proof::model()
			->select(['id'])
			->whereEmail(Email::model()->select(['id'])->whereFromEmail($from)->get())
			->get();

		ProofLib::delete($this->reload($eProof));

		$this->assertEquals(Proof::DELETED, Proof::model()->whereId($eProof)->getValue('status'), 'contrôle du décor : le justificatif est à la corbeille');
		$this->assertDiscarded($this->getSpam($from), 'une adresse dont la structure a jeté le justificatif');

	}

	public function testAnAddressAcceptedByAnotherStructureIsDiscarded(): void {

		$from = 'ailleurs@example.org';
		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		if($this->assertDecorPresent($eStructureOther->notEmpty(), 'la structure F2 du décor') === FALSE) {
			return;
		}

		$emails = $this->inStructure($eStructureOther, fn() => $this->receiveFrom($from, item: [
			'Recipients' => [\company\ProofAddressLib::getCurrent($eStructureOther)->getEmail()],
		]));

		$this->assertEquals([[NULL, 1]], $emails, 'contrôle du décor : l\'autre structure importe son e-mail');
		$this->assertDiscarded($this->getSpam($from), 'une adresse que seule une autre structure connaît');

	}

	/** Un expéditeur connu s'arrête comme les autres : rien n'est importé, et seul un membre qui dépose reçoit une réponse. */
	public function testAKnownSenderStopsAtTheLimitAndAtAnExpiredAddress(): void {

		$eUser = $this->createMember(\structure\Role::DENIED);
		$eUserDenied = $this->createMember(\structure\Role::DENIED, accountingProof: FALSE);
		$from = 'factures@fournisseur.example.org';

		$this->assertEquals([[NULL, 1]], $this->receiveFrom($from), 'contrôle du décor : la structure garde un justificatif de cette adresse');

		$this->fillDay();

		foreach([
			[EmailLib::LIMIT, self::NOW],
			[EmailLib::EXPIRED, self::DATE_EXPIRED],
		] as [$reason, $date]) {

			$this->setClock($date);

			foreach([
				[$eUser['email'], $eUser['email'], 'un membre qui dépose'],
				[$eUserDenied['email'], NULL, 'un membre qui ne dépose pas'],
				[$from, NULL, 'une adresse connue'],
			] as [$address, $to, $who]) {

				$proofs = $this->countProofs();

				$emails = array_map(fn(Email $eEmail) => [$eEmail['reason'], $eEmail['to']], $this->receive($this->getSpam($address)));

				$what = $reason.', '.$who;

				$this->assertEquals([[$reason, $to]], $emails, $what.' : le motif, et à qui part la réponse');
				$this->assertEquals($proofs, $this->countProofs(), $what.' : aucun justificatif');

			}

		}

	}

	public function testAnEmailWithoutSenderIsTraced(): void {

		$payload = $this->getPayload('email-attachment', ['From' => ['Name' => NULL, 'Address' => NULL]]);

		$this->assertEquals([], $this->receive($payload), 'rien n\'est traité');

		$eProofEmailHistory = $this->getTraces($payload)->first();

		$this->assertEquals(
			[\company\ProofEmailHistory::NO_SENDER, NULL],
			[$eProofEmailHistory['reason'], $eProofEmailHistory['fromEmail']],
			'le motif, sans expéditeur'
		);

	}

	public function testAStructureWithoutProofsIsTraced(): void {

		// Une ferme de formation n'accepte pas les dépôts (`ProofAddressLib::acceptStructure()`). Aucun écran ne
		// change le type d'une structure, `build()` n'a rien à vérifier ici : la transaction du test l'annule.
		\structure\Structure::model()->update($this->getStructureFull(), ['producerType' => \structure\Structure::TRAINING]);

		$payload = $this->getPayload('email-attachment');

		$this->assertEquals([], $this->receive($payload), 'rien n\'est traité');

		$eProofEmailHistory = $this->getTraces($payload)->first();

		$this->assertEquals(
			[\company\ProofEmailHistory::CLOSED, $this->getStructureFull()['id'], 'camille@example.org'],
			[$eProofEmailHistory['reason'], $eProofEmailHistory['structure']['id'], $eProofEmailHistory['fromEmail']],
			'la structure qui refuse les dépôts est nommée'
		);

	}

	public function testAnAcceptedEmailKeepsItsSender(): void {

		$payload = $this->getPayload('email-attachment', ['SpamScore' => ProofSetting::EMAIL_SPAM_SCORE]);

		$this->assertEquals(1, count($this->receive($payload)), 'au seuil, l\'e-mail est importé');

		$cProofEmailHistory = $this->getTraces($payload);

		$this->assertEquals(1, $cProofEmailHistory->count(), 'une trace');

		$eProofEmailHistory = $cProofEmailHistory->first();

		$this->assertEquals(
			[NULL, 'camille@example.org', (float)ProofSetting::EMAIL_SPAM_SCORE, $this->eProofAddress['id']],
			[$eProofEmailHistory['reason'], $eProofEmailHistory['fromEmail'], $eProofEmailHistory['spamScore'], $eProofEmailHistory['proofAddress']['id']],
			'accepté : la note et l\'expéditeur, que l\'administration ne lirait pas dans la base de la structure'
		);

		$this->receive($payload);

		$this->assertEquals(1, $this->getTraces($payload)->count(), 'Brevo rejoue l\'appel : pas de seconde trace');

	}

	/** La file peut traiter un relevé bancaire dès qu'il est écrit : sa note est déjà au journal. */
	public function testAnAcceptedEmailIsTracedBeforeItsProofs(): void {

		$payload = $this->getPayload('email-attachment');
		$traces = NULL;

		$count = function() use($payload, &$traces): void {
			$traces ??= $this->getTraces($payload)->count();
		};

		$model = new \ReflectionProperty(ProofElement::class, 'model');
		$modelInitial = Proof::model();

		$model->setValue(NULL, new class($count) extends ProofModel {

			public function __construct(private \Closure $count) {
				parent::__construct();
			}

			public function insert(&$value): int {

				($this->count)();

				return parent::insert($value);

			}

		});

		try {
			$emails = $this->receive($payload);
		} finally {
			$model->setValue(NULL, $modelInitial);
		}

		$this->assertEquals([1, 1], [count($emails), $emails[0]['cProof']->count()], 'contrôle du décor : un justificatif est écrit');
		$this->assertEquals(1, $traces, 'la trace existe quand le justificatif naît');

	}

	public function testAnEmailOverTheDailyLimitIsNotTraced(): void {

		$this->fillDay();

		$payload = $this->getPayload('email-attachment');

		$emails = $this->receive($payload, [self::TOKEN => FALSE]);

		$this->assertEquals(EmailLib::LIMIT, $emails[0]['reason'], 'contrôle du décor : le plafond du jour est atteint');
		$this->assertEquals(0, $this->getTraces($payload)->count(), 'sa ligne dans la structure est sa trace : rien ne bornerait celle du journal');

	}

	public function testOutOfRangeValuesDoNotStopTheReception(): void {

		$from = str_repeat('a', 300)."\xff@example.org";

		$payload = $this->getPayload('email-attachment', [
			'Recipients' => ['exemple-zzzzzzzz@'.ProofSetting::EMAIL_DOMAIN],
			'From' => ['Name' => NULL, 'Address' => $from],
			'SpamScore' => 5000,
		]);

		$this->assertEquals([], $this->receive($payload), 'l\'adresse inconnue écarte l\'e-mail, sans exception');

		$eProofEmailHistory = $this->getTraces($payload)->first();

		$this->assertEquals(
			[\company\ProofEmailHistory::model()->getPropertyRange('fromEmail')[1], TRUE, \company\ProofEmailHistory::model()->getPropertyRange('spamScore')[1]],
			[mb_strlen($eProofEmailHistory['fromEmail']), mb_check_encoding($eProofEmailHistory['fromEmail'], 'UTF-8'), $eProofEmailHistory['spamScore']],
			'l\'expéditeur coupé et rendu lisible, la note ramenée à ce que la colonne accepte'
		);

	}

	public function testAValueRefusedByBuildDoesNotStopTheReception(): void {

		$payload = $this->getPayload('email-attachment', [
			'Recipients' => ['exemple-zzzzzzzz@'.ProofSetting::EMAIL_DOMAIN],
		]);

		$refused = NULL;

		try {
			\company\ProofEmailHistoryLib::trace(new \company\ProofEmailHistory(['structure' => new \structure\Structure(), 'proofAddress' => new \company\ProofAddress()]), [
				'recipient' => NULL,
				'fromEmail' => NULL,
				'spamScore' => NULL,
				'reason' => 'motif-inconnu',
				'messageKey' => sha1(first($payload['items'][0]['Uuid'])),
			]);
		} catch(\FailAction $e) {
			$refused = $e;
		}

		$this->assertEquals([TRUE, 0], [$refused !== NULL, $this->getTraces($payload)->count()], 'build() refuse un motif hors de l\'enum, et rien n\'est écrit');

		// La réception n'a pas de chemin qui pose un motif hors de l'enum : la trace est appelée telle que `receive()` l'appelle
		$trace = new \ReflectionMethod(EmailLib::class, 'trace');
		$trace->invoke(NULL, $payload['items'][0], 'motif-inconnu');

		$this->assertEquals(0, $this->getTraces($payload)->count(), 'le refus reste dans la trace, sans exception pour la réception');

	}

	public function testTheRefusalsOfADayAreCapped(): void {

		for($refusal = 0; $refusal < \company\ProofEmailHistoryLib::REFUSED_PER_DAY; $refusal++) {

			// Le décor du plafond : des refus déjà tracés aujourd'hui, sans passer par cinq cents réceptions
			\company\ProofEmailHistoryLib::create(new \company\ProofEmailHistory([
				'reason' => \company\ProofEmailHistory::NO_RECIPIENT,
				'messageKey' => sha1('plafond-'.$refusal),
			]));

		}

		$payload = $this->getPayload('email-attachment', ['SpamScore' => ProofSetting::EMAIL_SPAM_SCORE + 1]);

		$this->receive($payload);

		$this->assertEquals(0, $this->getTraces($payload)->count(), 'au-delà du plafond, un refus n\'est plus tracé');

		$payload = $this->getPayload('email-attachment');

		$this->receive($payload);

		$this->assertEquals(1, $this->getTraces($payload)->count(), 'un e-mail accepté l\'est toujours');

	}

	public function testOldTracesAreCleaned(): void {

		$payload = $this->getPayload('email-attachment', ['SpamScore' => ProofSetting::EMAIL_SPAM_SCORE + 1]);
		$this->receive($payload);

		$this->setClock(\Clock::now()->modify('+'.\company\ProofEmailHistoryLib::MONTHS.' months')->modify('-1 day')->format('Y-m-d H:i:s'));

		\company\ProofEmailHistoryLib::clean();

		$this->assertEquals(1, $this->getTraces($payload)->count(), 'gardée trois mois');

		$this->setClock(\Clock::now()->modify('+2 days')->format('Y-m-d H:i:s'));

		\company\ProofEmailHistoryLib::clean();

		$this->assertEquals(0, $this->getTraces($payload)->count(), 'retirée ensuite');

	}

	public function testTheAdminCountsEachReason(): void {

		$this->receive($this->getPayload('email-attachment', ['SpamScore' => ProofSetting::EMAIL_SPAM_SCORE + 1]));
		$this->receive($this->getPayload('email-attachment'));

		$search = new \Search(['id' => $this->getStructureFull()['id']]);

		$counts = \company\ProofEmailHistoryLib::countForAdmin($search);

		$this->assertEquals(
			[1, 1, 2],
			[$counts['reasons'][\company\ProofEmailHistoryLib::ACCEPTED], $counts['reasons'][\company\ProofEmailHistory::SPAM], $counts['total']],
			'un accepté, un spam'
		);

		$search->set('reason', \company\ProofEmailHistoryLib::ACCEPTED);

		$cProofEmailHistory = \company\ProofEmailHistoryLib::getForAdmin($search, 0);

		$this->assertEquals(
			[1, 1, NULL, 'camille@example.org'],
			[\company\ProofEmailHistoryLib::countForAdmin($search)['total'], $cProofEmailHistory->count(), $cProofEmailHistory->first()['reason'], $cProofEmailHistory->first()['fromEmail']],
			'le filtre des acceptés ne garde que les acceptés, avec leur expéditeur'
		);

	}

	/** Le nom de la structure se cherche comme sur le registre des justificatifs, par un bout, à côté du motif. */
	public function testTheAdminFindsAStructureByItsName(): void {

		$this->receive($this->getPayload('email-attachment', ['SpamScore' => ProofSetting::EMAIL_SPAM_SCORE + 1]));
		$this->receive($this->getPayload('email-attachment'));

		$eStructure = $this->getStructureFull();
		$name = 'zzJardin '.uniqid();

		\structure\Structure::model()->update(new \structure\Structure(['id' => $eStructure['id']]), ['name' => $name.' d\'en bas']);

		foreach([
			'un bout du nom' => [['name' => mb_strtoupper(mb_substr($name, 2))], 2],
			'le nom et le motif' => [['name' => $name, 'reason' => \company\ProofEmailHistory::SPAM], 1],
			'un nom d\'aucune structure' => [['name' => $name.' d\'en haut'], 0],
		] as $case => [$criteria, $number]) {

			$search = new \Search($criteria);
			$cProofEmailHistory = \company\ProofEmailHistoryLib::getForAdmin($search, 0);

			$this->assertEquals([$number, $number], [$cProofEmailHistory->count(), \company\ProofEmailHistoryLib::countForAdmin($search)['total']], $case);
			$this->assertEquals(array_fill(0, $number, $eStructure['id']), array_values($cProofEmailHistory->makeArray(fn($eProofEmailHistory) => $eProofEmailHistory['structure']['id'])), $case.' : la structure trouvée');

		}

	}

	/** Un e-mail avec sa pièce jointe, au-dessus de la note de spam. */
	private function getSpam(string $from): array {

		return $this->getPayload('email-attachment', [
			'From' => ['Name' => NULL, 'Address' => $from],
			'SpamScore' => self::SPAM_SCORE,
		]);

	}

	/**
	 * Un e-mail sous la note de spam.
	 *
	 * @return array Le motif et le nombre de justificatifs de chaque e-mail traité
	 */
	private function receiveFrom(string $from, string $capture = 'email-attachment', array $item = []): array {

		$emails = $this->receive($this->getPayload($capture, ['From' => ['Name' => NULL, 'Address' => $from]] + $item));

		return array_map(fn(Email $eEmail) => [$eEmail['reason'], $eEmail['cProof']->count()], $emails);

	}

	/** Le plafond du jour atteint. */
	private function fillDay(): void {

		for($email = EmailLib::countToday(); $email < ProofSetting::EMAIL_PER_DAY; $email++) {

			// Hors build() : le décor remplit la journée de lignes que build() accepterait telles quelles
			EmailLib::create(new Email([
				'messageKey' => sha1(random_bytes(16)),
				'fromEmail' => 'decor@example.org',
				'createdAt' => \Clock::datetime(),
			]));

		}

	}

	/**
	 * Importé au nom de `$eUser`, vide pour qui ne dépose pas, avec une réponse à qui a écrit et une trace qui porte sa note.
	 */
	private function assertImported(array $payload, \user\User $eUser, string $what): Email {

		$from = $payload['items'][0]['From']['Address'];
		$emails = $this->receive($payload);

		$this->assertEquals([[NULL, $from, [$eUser->empty() ? NULL : $eUser['id']]]], array_map(fn(Email $eEmail) => [
			$eEmail['reason'],
			$eEmail['to'],
			Proof::model()
				->select(['createdBy'])
				->whereEmail($eEmail)
				->getCollection()
				->makeArray(fn(Proof $eProof) => $eProof['createdBy']->empty() ? NULL : $eProof['createdBy']['id']),
		], $emails), $what.' : un justificatif, au nom de qui dépose, et la réponse à qui a écrit');

		$this->assertEquals(
			[[NULL, $from, self::SPAM_SCORE]],
			$this->getTraces($payload)->makeArray(fn(\company\ProofEmailHistory $eProofEmailHistory) => [$eProofEmailHistory['reason'], $eProofEmailHistory['fromEmail'], $eProofEmailHistory['spamScore']]),
			$what.' : tracé comme accepté, avec sa note'
		);

		return $emails[0] ?? new Email();

	}

	private function assertDiscarded(array $payload, string $what): void {

		$emails = $this->countEmails();
		$proofs = $this->countProofs();

		$this->assertEquals([], $this->receive($payload), $what.' : rien n\'est traité, donc aucune réponse');
		$this->assertEquals([$emails, $proofs], [$this->countEmails(), $this->countProofs()], $what.' : rien n\'est écrit dans la structure');

		$this->assertEquals(
			[\company\ProofEmailHistory::SPAM],
			$this->getTraces($payload)->makeArray(fn(\company\ProofEmailHistory $eProofEmailHistory) => $eProofEmailHistory['reason']),
			$what.' : une trace, avec son motif'
		);

	}

	private function getTraces(array $payload): \Collection {

		return \company\ProofEmailHistory::model()
			->select(\company\ProofEmailHistory::getSelection())
			->whereMessageKey(sha1(first($payload['items'][0]['Uuid'])))
			->getCollection();

	}

}
?>
