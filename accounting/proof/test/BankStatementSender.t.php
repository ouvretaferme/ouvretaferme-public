<?php
namespace proof;

/**
 * Le relevé bancaire reçu par e-mail attend qu'une personne qui gère la comptabilité importe un premier relevé de la même
 * adresse et du même IBAN (chantier pieces-justificatives, lot releve-expediteur, décidé le 2026-12-23) :
 * - d'une adresse que personne n'a validée, membre de l'équipe compris, il ne crée aucun import, que son IBAN désigne
 *   un compte ou non ;
 * - ce geste laisse partir les relevés suivants de la même adresse pour le même compte, et ceux qui attendaient, sous la
 *   règle de l'IBAN (`BankStatementLib::getBankAccount()`) ; l'adresse se compare sans la casse, et à la lettre près ;
 * - le relevé d'un autre IBAN attend sa propre validation, et un relevé importé sur un autre compte que celui de son IBAN
 *   ne valide pas cet IBAN ;
 * - seul le geste valide : ni un import parti sans personne, ni un relevé d'une autre structure ;
 * - l'import du geste supprimé, refusé ou en erreur retire la validation, comme la suppression de l'import d'un relevé
 *   parti seul depuis, jusqu'au prochain geste, pour tous les comptes de l'adresse ;
 * - un relevé retiré de la banque ou refusé ne repart que par ce geste ;
 * - un relevé reçu au-dessus de la note de spam attend ce geste même d'une adresse validée, et la fiche le dit avant la
 *   file comme après (décidé le 2026-12-25) ;
 * - un relevé déposé à la main ou par une clé d'API ne connaît pas cette attente ;
 * - la fiche qui propose le choix du compte présélectionne le seul compte actif dont l'IBAN est imprimé sur le relevé,
 *   sauf celui dont l'import vient de le refuser, et rien ne part sans le geste (demandé le 2026-12-23) ;
 * - la fiche demande de vérifier l'expéditeur d'un relevé reçu par e-mail, et n'annonce l'import des prochains que pour
 *   le compte de l'IBAN ; elle dit où en est l'import, et ne propose rien à qui ne gère pas la comptabilité ;
 * - « Ignorer » fait taire ce relevé et les suivants du même expéditeur et du même IBAN, validés ou non, même quand ils
 *   citent un second IBAN ou se lisent lentement ; sans un seul IBAN lu ou sans expéditeur, il ne vaut que pour ce relevé
 *   (demandé le 2026-12-23) ;
 * - importer un relevé ignoré sur le compte de son IBAN laisse partir ceux qui arrivent ensuite, jamais ceux qui sont déjà
 *   ignorés ;
 * - un relevé restauré de la corbeille repart dans la file, qui ne l'a pas jugé ;
 * - un PDF long à lire ne retient pas la fiche, qui laisse choisir le compte, et part toujours seul par la file.
 *
 * Chaque relevé arrive par la réception des e-mails, et la file le traite comme le cron, sans personne en ligne. La
 * lecture qui pose sa nature n'est pas jouée, celle de la banque non plus : l'import reste en lecture.
 *
 * Lancement : dev/test package=proof file=BankStatementSender
 */
class BankStatementSenderTest extends EmailFixtureTest {

	const SENDER = 'releves@banque-du-decor.example.org';

	const IBAN = 'FR76 1010 7001 0112 3456 7890 129';

	const IBAN_OTHER = 'FR76 3000 4000 0312 3456 7890 143';

	/** Celui d'aucun compte du décor. */
	const IBAN_FREE = 'FR76 3000 6000 0112 3456 7890 189';

	/** Ce que la fiche dit à qui consulte sans pouvoir importer. */
	const WAITING = 'Seul un utilisateur qui gère la comptabilité';

	/** La phrase qui annonce l'import des prochains relevés, que `ProofStatement` masque pour un autre compte. */
	const NEXT = 'data-proof-statement-next';

	const STARTING = 'va commencer';

	const IGNORE = 'doIgnoreBankStatement';

	const SPAM_SCORE = ProofSetting::EMAIL_SPAM_SCORE + 0.1;

	/** Les relevés que l'import a rangés dans ses médias, que l'annulation de la transaction ne défait pas. */
	private array $hashes = [];

	private \bank\BankAccount $eBankAccount;

	public function setUp(): void {

		parent::setUp();

		$this->connectAuthor();

		\queue\QueueLib::setDiscard(TRUE);

		// Sans lecture sur l'installation, l'import naîtrait refusé. Celle du décor n'est jamais appelée
		new \ReflectionProperty(\bank\ReaderLib::class, 'reader')->setValue(NULL, array_fill_keys(\bank\ReaderLib::OPERATIONS, fn() => throw new \Exception('The reading of the decor is never called')));

		// Hors de `build()`, qui ne connaît pas de geste qui désactive tous les comptes : le cas ne lit que les siens
		\bank\BankAccount::model()
			->whereStatus(\bank\BankAccount::ACTIVE)
			->update(['status' => \bank\BankAccount::INACTIVE]);

		$this->eBankAccount = \bank\BankFixtureTest::createBankAccount();

		// Hors de `build()`, qui demanderait le BIC d'une demande de remboursement : le cas ne pose que l'IBAN
		$this->eBankAccount['iban'] = BankStatementLib::normalizeIban(self::IBAN);
		\bank\BankAccount::model()->select(['iban'])->update($this->eBankAccount);

	}

	public function tearDown(): void {

		\queue\QueueLib::setDiscard(FALSE);

		new \ReflectionProperty(\bank\ReaderLib::class, 'reader')->setValue(NULL, NULL);

		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete('bank-statement/'.$hash.'.'.\media\MediaUi::getExtension($hash));
		}

		$this->hashes = [];

		parent::tearDown();

	}

	public function testAnUnknownSenderWaitsWithOrWithoutIban(): void {

		$imports = \bank\Import::model()->count();

		$eProof = $this->receiveStatement();
		$this->treat($eProof);
		$this->assertWaits($eProof, 'IBAN reconnu');

		$eProofWithoutIban = $this->receiveStatement(iban: NULL);
		$this->treat($eProofWithoutIban);
		$this->assertWaits($eProofWithoutIban, 'sans IBAN');

		$this->assertEquals($imports, \bank\Import::model()->count(), 'aucun import n\'est créé');

		$this->assertEquals(FALSE, BankStatementLib::isSenderValidated($this->reload($eProof), $this->eBankAccount), 'l\'expéditeur n\'est pas validé');

	}

	public function testAValidatedSenderFollowsTheIban(): void {

		$this->validate($this->receiveStatement());

		$eProof = $this->receiveStatement();
		$this->treat($eProof);

		$this->assertLeft($eProof, 'le suivant de la même adresse part seul');

		// La règle du compte ne bouge pas : l'adresse validée ne désigne pas de compte à la place de l'IBAN
		$eProofWithoutIban = $this->receiveStatement(iban: NULL);
		$this->treat($eProofWithoutIban);
		$this->assertWaits($eProofWithoutIban, 'adresse validée, sans IBAN');

		$eProofOther = $this->receiveStatement('releves@autre-banque.example.org');
		$this->treat($eProofOther);
		$this->assertWaits($eProofOther, 'une autre adresse');

	}

	/** Une adresse validée pour un compte ne l'est pas pour un autre : le relevé de chaque IBAN attend son propre geste. */
	public function testTheValidationIsForTheAccountOfTheIban(): void {

		$eBankAccountOther = $this->createAccount(['iban' => self::IBAN_OTHER]);

		$eProofOther = $this->receiveStatement(iban: self::IBAN_OTHER);
		$this->treat($eProofOther);
		$this->assertWaits($eProofOther, 'contrôle du décor');

		$eProof = $this->receiveStatement();
		$pushed = $this->getPushed([$eProof, $eProofOther], fn() => $this->validate($eProof));
		$this->assertEquals([$eProofOther['id']], $pushed, 'celui qui attend repasse par la file');

		$this->treat($eProofOther);
		$this->assertWaits($eProofOther, 'un autre IBAN de la même adresse');
		$this->assertTrue($this->hasForm($this->getCard($eProofOther, \structure\Role::FULL)), 'sa fiche propose toujours l\'import');

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'témoin : l\'IBAN validé part seul');

		$this->validate($eProofOther, $eBankAccountOther);

		foreach([[self::IBAN, $this->eBankAccount], [self::IBAN_OTHER, $eBankAccountOther]] as [$iban, $eBankAccount]) {
			$eProofBoth = $this->receiveStatement(iban: $iban);
			$this->treat($eProofBoth);
			$this->assertLeft($eProofBoth, 'les deux IBAN validés, chacun part à son compte', $eBankAccount);
		}

	}

	/** Importé à la main sur un autre compte que celui de son IBAN, le relevé ne valide pas cet IBAN. */
	public function testAnotherAccountChosenDoesNotValidateTheIban(): void {

		$eBankAccountOther = $this->createAccount(['iban' => self::IBAN_OTHER]);

		$this->validate($this->receiveStatement(), $eBankAccountOther);

		$eProof = $this->receiveStatement();
		$this->treat($eProof);
		$this->assertWaits($eProof, 'le compte de son IBAN n\'a pas été validé');

		$this->validate($eProof);

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'témoin : importé sur le compte de son IBAN, il valide');

	}

	/** Un import supprimé ne dit plus son compte : le retrait vaut pour tous les comptes de l'adresse. */
	public function testAWithdrawalIsForEveryAccountOfTheSender(): void {

		$eBankAccountOther = $this->createAccount(['iban' => self::IBAN_OTHER]);

		$this->validate($this->receiveStatement());
		$this->deleteImport($this->validate($this->receiveStatement(iban: self::IBAN_OTHER), $eBankAccountOther));

		foreach([self::IBAN, self::IBAN_OTHER] as $iban) {
			$eProof = $this->receiveStatement(iban: $iban);
			$this->treat($eProof);
			$this->assertWaits($eProof, 'après la suppression du dernier import, IBAN '.$iban);
		}

	}

	public function testTheSenderIsComparedWithoutCaseButToTheLetter(): void {

		$this->validate($this->receiveStatement('Releves@Banque-Du-Decor.example.org'));

		$eProof = $this->receiveStatement('releves@banque-du-decor.EXAMPLE.org');
		$this->treat($eProof);
		$this->assertLeft($eProof, 'la casse ne distingue pas deux adresses');

		// La colonne confond les accents dans ses comparaisons : l'adresse voisine reste une autre adresse
		$eProofAccent = $this->receiveStatement('relevés@banque-du-decor.example.org');
		$this->treat($eProofAccent);
		$this->assertWaits($eProofAccent, 'un accent fait une autre adresse');

	}

	public function testAMemberIsValidatedLikeAnyoneElse(): void {

		$eUser = $this->createMember(\structure\Role::FULL, admin: TRUE);

		$eProof = $this->receiveStatement($eUser['email']);

		$this->assertTrue($eProof['createdBy']->is($eUser), 'contrôle du décor : le dépôt est reconnu à l\'adresse du membre');

		$this->treat($eProof);
		$this->assertWaits($eProof, 'l\'adresse d\'un membre qui gère la comptabilité');

	}

	/** Une adresse validée est celle qu'un faux relevé imiterait : noté spam, il attend une personne. */
	public function testASpamStatementOfAValidatedSenderWaits(): void {

		$this->validate($this->receiveStatement());

		$eProofBelow = $this->receiveStatement(item: ['SpamScore' => ProofSetting::EMAIL_SPAM_SCORE]);
		$eProof = $this->receiveStatement(item: ['SpamScore' => self::SPAM_SCORE]);

		foreach([\structure\Role::FULL, \structure\Role::LIMITED] as $role) {
			$this->assertTrue(str_contains($this->getCard($eProofBelow, $role), self::STARTING), 'à la note, avant la file : l\'import est annoncé, rôle '.$role);
		}

		$this->treat($eProofBelow);
		$this->assertLeft($eProofBelow, 'à la note, il part seul');

		foreach(['avant la file', 'jugé par la file'] as $why) {

			$this->assertTrue($this->hasForm($this->getCard($eProof, \structure\Role::FULL)), 'noté spam, '.$why.' : qui gère la comptabilité peut l\'importer');
			$this->assertTrue(str_contains($this->getCard($eProof, \structure\Role::LIMITED), self::WAITING), 'noté spam, '.$why.' : en consultation, la fiche dit qui peut l\'importer');

			$this->treat($eProof);

		}

		$this->assertWaits($eProof, 'noté spam, d\'une adresse validée');

		$eProofNext = $this->receiveStatement();

		$this->assertEquals([$eProof['id']], $this->getPushed([$eProof], fn() => $this->validate($eProofNext)), 'contrôle du décor : importer un autre relevé de l\'adresse le remet dans la file');

		$this->treat($eProof);
		$this->assertWaits($eProof, 'noté spam, l\'adresse validée de nouveau');

		$this->validate($eProof);

	}

	/** Importé par une personne, le relevé noté spam valide l'adresse comme un autre, sans faire partir le prochain noté spam. */
	public function testASpamStatementImportedByHandValidatesTheSender(): void {

		// Sous la note, l'adresse devient connue : la réception écarterait sinon le relevé noté spam
		$this->treat($this->receiveStatement());

		$eProof = $this->receiveStatement(item: ['SpamScore' => self::SPAM_SCORE]);
		$this->treat($eProof);
		$this->assertWaits($eProof, 'noté spam, d\'une adresse que personne n\'a validée');

		$this->validate($eProof);

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'le suivant, sous la note');

		$eProofSpam = $this->receiveStatement(item: ['SpamScore' => self::SPAM_SCORE]);
		$this->treat($eProofSpam);
		$this->assertWaits($eProofSpam, 'le suivant, noté spam');

	}

	/** Le journal ne garde la trace que trois mois : sans elle, le relevé suit la validation de l'adresse. */
	public function testAStatementWithoutItsTraceFollowsTheValidation(): void {

		$this->validate($this->receiveStatement());

		$eProof = $this->receiveStatement(item: ['SpamScore' => self::SPAM_SCORE]);
		$this->treat($eProof);
		$this->assertWaits($eProof, 'contrôle du décor : noté spam, avec sa trace');

		$messageKey = Email::model()->whereId($eProof['email'])->getValue('messageKey');

		// Hors du Lib : la purge du produit retirerait aussi les traces des autres structures de la dev
		\company\ProofEmailHistory::model()->whereMessageKey($messageKey)->delete();

		$this->treat($eProof);
		$this->assertLeft($eProof, 'sans trace');

	}

	public function testAnImportDeletedOrRefusedWithdrawsTheValidation(): void {

		foreach([\bank\Import::REFUSED, \bank\Import::ERROR, NULL] as $status) {

			$sender = 'releves-'.($status ?? 'supprime').'@banque.example.org';

			$eImport = $this->validate($this->receiveStatement($sender));

			$eProofBefore = $this->receiveStatement($sender);
			$this->treat($eProofBefore);
			$this->assertLeft($eProofBefore, 'contrôle du décor : l\'adresse est validée');

			if($status === NULL) {

				$this->deleteImport($eImport);

			} else {
				// Hors de `build()` : le statut vient de la lecture du relevé par la banque, que le cas ne joue pas
				\bank\Import::model()->update($eImport, ['status' => $status]);
			}

			$eProof = $this->receiveStatement($sender);
			$this->treat($eProof);
			$this->assertWaits($eProof, 'import '.($status ?? 'supprimé'));

		}

	}

	/** Un import parti de lui-même, comme avant cette règle, n'est la validation de personne. */
	public function testAnImportNobodySentDoesNotValidate(): void {

		$eProof = $this->receiveStatement();
		$eImport = $this->validate($eProof);

		\bank\Import::model()->update($eImport, ['createdBy' => new \user\User()]);

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertWaits($eProofNext, 'un import sans auteur');

	}

	public function testTheWaitingStatementsOfTheSenderLeaveToo(): void {

		$eProof = $this->receiveStatement();
		$eProofWaiting = $this->receiveStatement(mb_strtoupper(self::SENDER));
		$eProofOther = $this->receiveStatement('releves@autre-banque.example.org');
		$eProofTrashed = $this->receiveStatement();

		foreach([$eProof, $eProofWaiting, $eProofOther, $eProofTrashed] as $eProofReceived) {
			$this->treat($eProofReceived);
			$this->assertWaits($eProofReceived, 'contrôle du décor');
		}

		$this->trash($eProofTrashed);

		$pushed = $this->getPushed([$eProof, $eProofWaiting, $eProofOther, $eProofTrashed], fn() => $this->validate($eProof));

		$this->assertEquals([$eProofWaiting['id']], $pushed, 'seul celui qui attend de la même adresse repart dans la file, sans celui de la corbeille');

		$this->treat($eProofWaiting);
		$this->assertLeft($eProofWaiting, 'il part au compte de son IBAN');

		$this->treat($eProofOther);
		$this->assertWaits($eProofOther, 'une autre adresse');

	}

	/**
	 * L'import d'un relevé parti seul, supprimé dans la banque : ni la correction de sa fiche ni la validation d'un autre
	 * relevé ne le renvoie, le choix du compte à la main si.
	 */
	public function testAStatementWithdrawnFromTheBankOnlyLeavesByHand(): void {

		$this->validate($this->receiveStatement());

		$eProof = $this->receiveStatement();
		$this->treat($eProof);
		$eImport = $this->assertLeft($eProof, 'contrôle du décor : parti seul');

		$this->deleteImport($eImport);

		$this->setNature($eProof);
		$this->treat($eProof);
		$this->assertStays($eProof, $eImport, NULL, 'corrigé après la suppression');

		$eProofNext = $this->receiveStatement();

		$this->assertEquals([], $this->getPushed([$eProof, $eProofNext], fn() => $this->validate($eProofNext)), 'l\'adresse validée de nouveau, il ne repart pas dans la file');

		$this->treat($eProof);
		$this->assertStays($eProof, $eImport, NULL, 'l\'adresse validée de nouveau');

		$this->assertTrue($this->fill($eProof)['cBankAccount']->notEmpty(), 'la fiche propose l\'envoi à la main');
		$this->validate($eProof);

	}

	/** Un relevé que l'import a refusé, au dépôt ou après la lecture, ne repart lui aussi que par le choix du compte. */
	public function testARefusedStatementOnlyLeavesByHand(): void {

		$this->validate($this->receiveStatement());

		$eProofFiles = $this->receiveStatement();

		// Hors de `build()` : le refus que pose l'import au-delà des relevés qu'il lit à la fois
		Proof::model()->update($eProofFiles, ['bankImportRefusal' => Proof::FILES]);

		$eProofRead = $this->receiveStatement();
		$this->treat($eProofRead);
		$eImport = $this->assertLeft($eProofRead, 'contrôle du décor : parti seul');

		// Hors de `build()` : le statut vient de la lecture du relevé par la banque, que le cas ne joue pas
		\bank\Import::model()->update($eImport, ['status' => \bank\Import::REFUSED, 'refusal' => \bank\Import::ACCOUNT]);

		$proofs = [$eProofFiles, $eProofRead, $this->receiveStatement()];

		$this->assertEquals([], $this->getPushed($proofs, fn() => $this->validate($proofs[2])), 'un autre relevé envoyé à la main, aucun ne repart dans la file');

		foreach([[$eProofFiles, new \bank\Import(), Proof::FILES, 'refusé au dépôt'], [$eProofRead, $eImport, NULL, 'refusé après la lecture']] as [$eProof, $eImportKept, $refusal, $why]) {

			$this->setNature($eProof);
			$this->treat($eProof);
			$this->assertStays($eProof, $eImportKept, $refusal, $why.', puis corrigé');

			$this->assertTrue($this->fill($eProof)['cBankAccount']->notEmpty(), $why.' : la fiche propose l\'envoi à la main');
			$this->validate($eProof);

		}

	}

	/** Un faux relevé, parti seul de l'adresse imitée, se retire dans la banque : le suivant attend de nouveau. */
	public function testDeletingTheImportOfAStatementThatLeftAloneWithdrawsTheValidation(): void {

		$this->validate($this->receiveStatement());

		$eProofFalse = $this->receiveStatement();
		$this->treat($eProofFalse);
		$eImportFalse = $this->assertLeft($eProofFalse, 'contrôle du décor : parti seul');

		$eProofOther = $this->receiveStatement('releves@autre-banque.example.org');
		$this->validate($eProofOther);

		$this->deleteImport($eImportFalse);

		$eProof = $this->receiveStatement();
		$this->treat($eProof);
		$this->assertWaits($eProof, 'le suivant de la même adresse');

		$eProofOtherNext = $this->receiveStatement('releves@autre-banque.example.org');
		$this->treat($eProofOtherNext);
		$this->assertLeft($eProofOtherNext, 'une autre adresse reste validée');

		$this->validate($eProof);

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'un nouvel envoi à la main valide l\'adresse de nouveau');

	}

	/**
	 * Le geste sur un fichier que la banque a déjà, importé sans personne : le relevé se rattache à cet import, qui ne
	 * valide pas l'adresse, et ceux qui attendent restent en attente. Sa fiche n'annonce pas l'import des prochains.
	 */
	public function testAGestureOnAFileImportedByNobodyDoesNotValidate(): void {

		$content = self::getPdfWithPage(['Releve de compte '.bin2hex(random_bytes(4)), 'IBAN '.self::IBAN]);
		$eImport = $this->importFile($content);

		$this->assertTrue(\bank\ImportLib::getById($eImport['id'])['createdBy']->empty(), 'contrôle du décor : l\'import n\'a pas d\'auteur');

		$eProof = $this->receiveStatement(content: $content);
		$eProofWaiting = $this->receiveStatement();
		$this->treat($eProofWaiting);

		$card = $this->getCard($eProof, \structure\Role::FULL);
		$this->assertTrue($this->hasForm($card), 'contrôle du décor : la fiche propose le compte');
		$this->assertFalse(str_contains($card, self::NEXT), 'sans annoncer l\'import des prochains relevés');
		$this->assertTrue(str_contains($this->getCard($eProofWaiting, \structure\Role::FULL), self::NEXT), 'témoin : un fichier neuf l\'annonce');

		$this->assertTrue($this->validate($eProof)->is($eImport), 'contrôle du décor : rattaché à l\'import du même fichier');

		$this->treat($eProofWaiting);
		$this->assertWaits($eProofWaiting, 'celui qui attendait');

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertWaits($eProofNext, 'le suivant de la même adresse');

		$this->assertEquals([$eProofWaiting['id']], $this->getPushed([$eProofWaiting, $eProofNext], function() use($eProofNext): \bank\Import {
			return $this->validate($eProofNext);
		}), 'son envoi à la main valide l\'adresse');

	}

	/** Le geste fait taire l'expéditeur et l'IBAN : les autres IBAN de l'adresse et les autres adresses se proposent encore. */
	public function testIgnoringSilencesTheSenderAndTheIban(): void {

		$this->createAccount(['iban' => self::IBAN_OTHER]);

		$eProof = $this->receiveStatement();
		$eProofWaiting = $this->receiveStatement(mb_strtoupper(self::SENDER));
		$eProofIban = $this->receiveStatement(iban: self::IBAN_OTHER);
		$eProofSender = $this->receiveStatement('releves@autre-banque.example.org');

		foreach([$eProof, $eProofWaiting, $eProofIban, $eProofSender] as $eProofReceived) {
			$this->treat($eProofReceived);
			$this->assertWaits($eProofReceived, 'contrôle du décor');
			$this->assertTrue(str_contains($this->getCard($eProofReceived, \structure\Role::FULL), self::IGNORE), 'contrôle du décor : la fiche propose d\'ignorer');
		}

		$pushed = $this->getPushed([$eProof, $eProofWaiting, $eProofIban, $eProofSender], fn() => $this->ignore($eProof));

		sort($pushed);
		$this->assertEquals([$eProofWaiting['id'], $eProofIban['id']], $pushed, 'ceux de la même adresse repassent par la file');

		$this->assertIgnored($eProof, 'le relevé du geste');

		$this->assertEquals('', $this->getCard($eProofWaiting, \structure\Role::FULL), 'celui qui attendait se tait avant même la file');

		foreach([$eProof, $eProofWaiting, $this->receiveStatement()] as $eProofSilenced) {
			$this->treat($eProofSilenced);
			$this->assertIgnored($eProofSilenced, 'même expéditeur et même IBAN');
		}

		foreach([[$eProofIban, 'un autre IBAN'], [$eProofSender, 'une autre adresse']] as [$eProofOther, $why]) {
			$this->treat($eProofOther);
			$this->assertWaits($eProofOther, $why);
			$this->assertTrue($this->hasForm($this->getCard($eProofOther, \structure\Role::FULL)), $why.' : la fiche propose toujours l\'import');
		}

	}

	/** Ce qui est gardé ne dit ni l'adresse ni l'IBAN, et tient quand le justificatif ignoré est supprimé. */
	public function testWhatIsKeptOutlivesTheStatement(): void {

		$eProof = $this->receiveStatement();
		$this->ignore($eProof);

		$cStatementIgnored = StatementIgnored::model()->select(StatementIgnored::getSelection())->getCollection();

		$this->assertEquals(1, $cStatementIgnored->count(), 'une seule ligne');
		$this->assertEquals(1, preg_match('/^[0-9a-f]{8}$/', $cStatementIgnored->first()['senderIban']), 'huit caractères d\'une empreinte');

		// Hors de la suppression du produit, qui efface aussi les fichiers : le cas ne joue que la ligne disparue
		Proof::model()->delete($eProof);

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertIgnored($eProofNext, 'le suivant, justificatif ignoré supprimé');

	}

	/** Validés avant, l'expéditeur et l'IBAN ignorés ne partent plus seuls. */
	public function testIgnoringPrevailsOverTheValidation(): void {

		$this->validate($this->receiveStatement());

		$eProof = $this->receiveStatement();
		$this->ignore($eProof);

		$eProofNext = $this->receiveStatement();
		$this->assertEquals('', $this->getCard($eProofNext, \structure\Role::FULL), 'la fiche n\'annonce pas d\'import');

		foreach([$eProof, $eProofNext] as $eProofIgnored) {
			$this->treat($eProofIgnored);
			$this->assertIgnored($eProofIgnored, 'expéditeur et IBAN déjà validés');
		}

	}

	/** « Importer le relevé » sur l'un de deux relevés ignorés : l'autre reste ignoré, quoi que fasse la file, et les prochains partent. */
	public function testImportingOneIgnoredStatementLeavesTheOtherIgnored(): void {

		$eProofIgnored = $this->receiveStatement();
		$this->ignore($eProofIgnored);

		$eProof = $this->receiveStatement();
		$this->treat($eProof);
		$this->assertIgnored($eProof, 'contrôle du décor');

		$card = $this->getCard($eProof, \structure\Role::FULL, reopen: TRUE);
		$this->assertTrue($this->hasForm($card), 'l\'encart rouvert propose le compte');
		$this->assertTrue(str_contains($card, self::NEXT), 'et annonce l\'import des prochains');
		$this->assertFalse(str_contains($card, self::IGNORE), 'sans « Ignorer »');

		$this->assertTrue($this->hasImportGesture($eProof, \structure\Role::FULL), 'la fiche a « Importer le relevé »');
		$this->assertFalse($this->hasImportGesture($eProof, \structure\Role::LIMITED), 'pas pour qui consulte');
		$this->assertFalse($this->hasImportGesture($this->receiveStatement('releves@autre-banque.example.org'), \structure\Role::FULL), 'ni sur un relevé qui n\'est pas ignoré');

		$this->assertEquals([], $this->getPushed([$eProof, $eProofIgnored], fn() => $this->validate($eProof)), 'l\'autre ne repasse pas par la file');

		$this->treat($eProofIgnored);
		$this->assertIgnored($eProofIgnored, 'la file servie');

		$this->trash($eProofIgnored);
		ProofLib::restore($this->reload($eProofIgnored));
		$this->setNature($eProofIgnored);
		$this->treat($eProofIgnored);
		$this->assertIgnored($eProofIgnored, 'restauré et corrigé');

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'reçu ensuite');

	}

	/**
	 * Les deux pages qui dessinent les gestes d'un relevé, la fiche et son rapprochement à la main : celle qui ne lirait pas
	 * l'ignorance y perdrait « Importer le relevé ».
	 */
	public function testEveryPageThatDrawsTheGesturesReadsWhatIsIgnored(): void {

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -12.5, 'Opération du décor '.uniqid());

		foreach([
			['index', 'GET', []],
			['doAttach', 'POST', ['cashflow' => [(string)$eCashflow['id']]]],
		] as [$page, $method, $input]) {

			$eProof = $this->receiveStatement();
			$this->ignore($eProof);

			$action = $this->runPage($page, $method, ['id' => (string)$eProof['id']] + $input, 'proof/proof');
			$this->assertTrue($action instanceof \ViewAction, $page.' : la fiche se prépare');

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
			$actions = new ProofUi()->getReadActions($data->e, $data->acceptStorage);

			$this->assertTrue(str_contains($actions, encode(ProofUi::url($eProof).'&statement=1')), $page.' : « Importer le relevé », lu : '.$actions);

		}

	}

	/** Importé sur un autre compte que celui de son IBAN, le relevé ne change rien pour les prochains. */
	public function testImportingOnAnotherAccountKeepsIgnoring(): void {

		$eBankAccountOther = $this->createAccount(['iban' => self::IBAN_OTHER]);

		$eProof = $this->receiveStatement();
		$this->ignore($eProof);
		$this->validate($eProof, $eBankAccountOther);

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertIgnored($eProofNext, 'le suivant');

	}

	/** Importé sur un compte qui n'a pas encore d'IBAN, celui de son premier relevé : les prochains ne restent pas ignorés. */
	public function testImportingOnAnAccountWithoutIbanStopsIgnoring(): void {

		$eBankAccountNew = \bank\BankFixtureTest::createBankAccount();

		$this->ignore($this->receiveStatement(iban: self::IBAN_OTHER));

		$eProof = $this->receiveStatement(iban: self::IBAN_OTHER);
		$this->treat($eProof);
		$this->assertIgnored($eProof, 'contrôle du décor');

		$card = $this->getCard($eProof, \structure\Role::FULL, reopen: TRUE);
		$this->assertTrue($this->hasForm($card), 'l\'encart rouvert propose le compte');
		$this->assertFalse(str_contains($card, self::NEXT), 'sans annoncer l\'import des prochains, que cet import seul ne garantit pas');

		$this->validate($eProof, $eBankAccountNew);

		$eProofWaiting = $this->receiveStatement(iban: self::IBAN_OTHER);
		$this->treat($eProofWaiting);
		$this->assertWaits($eProofWaiting, 'avant la lecture de l\'import, l\'IBAN n\'est celui d\'aucun compte');

		\bank\BankAccountLib::updateIbanRead($eBankAccountNew, self::IBAN_OTHER);

		$eProofNext = $this->receiveStatement(iban: self::IBAN_OTHER);
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'après la lecture de l\'import', $eBankAccountNew);

	}

	/** L'import lu avant la levée a déjà donné au compte l'IBAN que la page ne lui connait pas : il n'est pas celui d'un autre. */
	public function testAnIbanReadMeanwhileIsTheOneOfTheAccount(): void {

		$eBankAccountNew = \bank\BankAccountLib::getById(\bank\BankFixtureTest::createBankAccount());
		\bank\BankAccountLib::updateIbanRead($eBankAccountNew, self::IBAN_OTHER);

		$eProof = $this->receiveStatement(iban: self::IBAN_OTHER);
		$this->ignore($eProof);

		$this->assertEquals(NULL, $eBankAccountNew['iban'], 'contrôle du décor : le compte lu par la page');
		BankStatementLib::removeIgnored($eProof, $eBankAccountNew);

		$this->assertFalse(StatementIgnoredLib::hasAny(), 'le couple n\'est plus ignoré');

	}

	/** Rien ne dit que l'IBAN du relevé est celui du compte choisi : les prochains relevés de cet IBAN restent ignorés. */
	public function testImportingDoesNotListenToAnIbanThatMayBeOfAnother(): void {

		$eBankAccountNew = \bank\BankFixtureTest::createBankAccount();

		$this->validate($this->receiveStatement());

		foreach([
			[self::IBAN, NULL, $eBankAccountNew, 'un compte sans IBAN, un relevé de l\'IBAN d\'un autre compte'],
			[self::IBAN_OTHER, self::getPdfWithPage(['Releve', 'IBAN '.self::IBAN_OTHER, 'Virement vers '.self::IBAN_FREE]), $eBankAccountNew, 'un compte sans IBAN, un relevé qui en cite deux'],
			[self::IBAN_OTHER, NULL, $this->eBankAccount, 'un compte qui a un autre IBAN'],
		] as [$iban, $content, $eBankAccount, $why]) {

			$this->ignore($this->receiveStatement(iban: $iban));

			$this->validate($this->receiveStatement(iban: $iban, content: $content), $eBankAccount);

			$eProofNext = $this->receiveStatement(iban: $iban);
			$this->treat($eProofNext);
			$this->assertIgnored($eProofNext, $why);

		}

	}

	/** Validé puis ignoré : le relevé qui cite un second IBAN et celui que la fiche n'a pas le temps de lire se taisent aussi. */
	public function testAValidatedAccountDoesNotImportWhatIsIgnored(): void {

		$this->validate($this->receiveStatement());
		$this->ignore($this->receiveStatement());

		foreach([
			[$this->getPdfWithTwoIbans(), 'un second IBAN'],
			[self::getPdfSlow('IBAN '.self::IBAN), 'lent à lire'],
		] as [$content, $why]) {
			$eProof = $this->receiveStatement(content: $content);
			$this->treat($eProof);
			$this->assertStays($eProof, new \bank\Import(), Proof::IGNORED, $why);
		}

	}

	/** Un compte personnel, qu'aucun compte bancaire de la structure ne porte : ses relevés ignorés le restent aussi. */
	public function testIgnoringAnIbanWithoutAccount(): void {

		$this->ignore($this->receiveStatement(iban: self::IBAN_OTHER));

		$eProof = $this->receiveStatement(iban: self::IBAN_OTHER);
		$this->treat($eProof);
		$this->assertIgnored($eProof, 'le suivant');

	}

	/** Le relevé d'un compte personnel ignoré, qui cite le compte professionnel validé : rien ne dit duquel il est. */
	public function testAStatementThatCitesAnIgnoredIbanWaits(): void {

		$this->validate($this->receiveStatement());
		$this->ignore($this->receiveStatement(iban: self::IBAN_OTHER));

		$eProof = $this->receiveStatement(content: $this->getPdfWithTwoIbans());

		$card = $this->getCard($eProof, \structure\Role::FULL);
		$this->assertTrue($this->hasForm($card), 'la fiche propose le compte avant la file');
		$this->assertFalse(str_contains($card, self::NEXT), 'sans annoncer l\'import des prochains');

		$this->treat($eProof);
		$this->assertWaits($eProof, 'deux IBAN, dont un ignoré');

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'témoin : le compte validé, cité seul');

	}

	/** La fiche annonce l'import des prochains : importé sur ce compte, le relevé à deux IBAN tient cette annonce. */
	public function testImportingAStatementWithTwoIbansStopsIgnoringItsAccount(): void {

		$this->ignore($this->receiveStatement());

		$eProof = $this->receiveStatement(content: $this->getPdfWithTwoIbans());
		$this->treat($eProof);
		$this->assertIgnored($eProof, 'contrôle du décor');
		$this->assertTrue(str_contains($this->getCard($eProof, \structure\Role::FULL, reopen: TRUE), self::NEXT), 'l\'encart rouvert annonce l\'import des prochains');

		$this->validate($eProof);

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'le suivant');

	}

	/** Un relevé retenu avant le geste sur un autre, ou que la file n'a pas encore jugé : ni encart, ni import annoncé pour rien. */
	public function testTheCardOfAnIgnoredSenderPromisesNothing(): void {

		$this->validate($this->receiveStatement());

		$eProofFiles = $this->receiveStatement();
		Proof::model()->update($eProofFiles, ['bankImportRefusal' => Proof::FILES]);
		$this->assertTrue($this->hasForm($this->getCard($eProofFiles, \structure\Role::FULL)), 'contrôle du décor : l\'encart du relevé refusé');

		$eProof = $this->receiveStatement();
		$this->assertTrue(str_contains($this->getCard($eProof, \structure\Role::FULL), self::STARTING), 'contrôle du décor : l\'import est annoncé');

		$this->ignore($this->receiveStatement());

		foreach([[$eProofFiles, 'trop de lectures en cours'], [$eProof, 'pas encore jugé']] as [$eProofSilenced, $why]) {

			$this->assertEquals('', $this->getCard($eProofSilenced, \structure\Role::FULL), $why.' : pas d\'encart');
			$this->assertTrue($this->hasImportGesture($eProofSilenced, \structure\Role::FULL), $why.' : « Importer le relevé »');

			$card = $this->getCard($eProofSilenced, \structure\Role::FULL, reopen: TRUE);
			$this->assertTrue($this->hasForm($card), $why.' : l\'encart rouvert propose le compte');
			$this->assertFalse(str_contains($card, self::STARTING), $why.' : sans annoncer d\'import');

		}

		$this->assertFalse(str_contains($this->getCard($eProof, \structure\Role::LIMITED), self::STARTING), 'ni à qui consulte');

	}

	/** La personne ignore le relevé pendant que la file lit son PDF : le refus de la file n'efface pas son choix. */
	public function testTheQueueDoesNotEraseWhatWasIgnoredMeanwhile(): void {

		$eProof = $this->receiveStatement();
		$eProofRead = $this->reload($eProof);
		$this->ignore($eProof);

		$writeRefusal = new \ReflectionMethod(BankStatementLib::class, 'writeRefusal');

		$writeRefusal->invoke(NULL, $eProofRead, Proof::ACCOUNT, FALSE);
		$this->assertStays($eProof, new \bank\Import(), Proof::IGNORED, 'la file');

		$writeRefusal->invoke(NULL, $eProofRead, Proof::FILES, TRUE);
		$this->assertStays($eProof, new \bank\Import(), Proof::FILES, 'témoin : le compte choisi à la main dit son refus');

	}

	/** Un relevé d'un compte validé, que la personne ignore pendant que la file lit son PDF, n'est pas importé. */
	public function testAStatementIgnoredWhileTheQueueReadsItIsNotImported(): void {

		$this->validate($this->receiveStatement());

		// Deux IBAN : le geste ne vaut que pour ce relevé, et rien d'autre que son refus ne le dit à la file
		$eProof = $this->receiveStatement(content: $this->getPdfWithTwoIbans());

		$ignore = function() use($eProof): void {
			$this->connectAuthor();
			$this->ignore($eProof);
			\user\ConnectionLib::setOnline(new \user\User());
		};

		// La file lit les comptes une fois le texte du PDF extrait : le geste arrive juste avant
		$model = new \ReflectionProperty(\bank\BankAccountElement::class, 'model');
		$modelInitial = \bank\BankAccount::model();

		$model->setValue(NULL, new class($ignore) extends \bank\BankAccountModel {

			public function __construct(private ?\Closure $ignore) {
				parent::__construct();
			}

			public function getCollection(mixed ...$arguments): \Collection {

				$ignore = $this->ignore;
				$this->ignore = NULL;

				if($ignore !== NULL) {
					$ignore();
				}

				return parent::getCollection(...$arguments);

			}

		});

		try {
			$this->treat($eProof);
		} finally {
			$model->setValue(NULL, $modelInitial);
		}

		$this->assertIgnored($eProof, 'le relevé du geste');

		$eProofNext = $this->receiveStatement(content: $this->getPdfWithTwoIbans());
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'témoin : le même relevé, que personne n\'ignore');

	}

	/** Sans un seul IBAN lu, ou sans expéditeur, le geste ne vaut que pour ce relevé, que la file laisse ignoré. */
	public function testIgnoringWithoutOneIbanIsOnlyForTheStatement(): void {

		$eProofDeposited = $this->depositOk(self::getPdfWithPage(['Releve de compte', 'IBAN '.self::IBAN]), 'releve.pdf');
		$this->setNature($eProofDeposited);
		Proof::model()->update($eProofDeposited, ['bankImportRefusal' => Proof::ACCOUNT]);

		foreach([
			[$this->receiveStatement(iban: NULL), $this->receiveStatement(iban: NULL), 'sans IBAN'],
			[$this->receiveStatement(content: $this->getPdfWithTwoIbans()), $this->receiveStatement(content: $this->getPdfWithTwoIbans()), 'deux IBAN'],
			[$eProofDeposited, $this->receiveStatement(), 'déposé à la main'],
		] as [$eProof, $eProofNext, $why]) {

			$this->ignore($eProof);
			$this->assertFalse(StatementIgnored::model()->exists(), $why.' : rien n\'est gardé pour les suivants');

			$this->treat($eProof);
			$this->assertIgnored($eProof, $why.' : le relevé du geste');

			$this->treat($eProofNext);
			$this->assertWaits($eProofNext, $why.' : le suivant');

		}

	}

	/** « Ignorer » est de la comptabilité, et ne fait rien d'un relevé que la file vient de faire partir. */
	public function testOnlyTheAccountingIgnoresAStatementThatHasNotLeft(): void {

		$eProof = $this->receiveStatement();
		$this->treat($eProof);

		foreach([\structure\Role::DENIED, \structure\Role::LIMITED] as $role) {

			$this->assertFalse(str_contains($this->getCard($eProof, $role), self::IGNORE), 'pas de bouton au rôle '.$role);

			$this->connectAs($role);
			$action = $this->runPageRolledBack('doIgnoreBankStatement', 'POST', ['id' => $eProof['id']], 'proof/proof');
			$this->connectAuthor();

			$this->assertFalse($action instanceof \ReloadAction, 'refusé au rôle '.$role);
			$this->assertWaits($eProof, 'geste refusé au rôle '.$role);
			$this->assertFalse(StatementIgnored::model()->exists(), 'rien n\'est ignoré, rôle '.$role);

		}

		$eImport = $this->validate($eProof);
		$this->assertFalse(str_contains($this->getCard($eProof, \structure\Role::FULL), self::IGNORE), 'importé, il n\'a plus le bouton');

		$action = $this->runPageRolledBack('doIgnoreBankStatement', 'POST', ['id' => $eProof['id']], 'proof/proof');

		$this->assertFalse($action instanceof \ReloadAction, 'la fiche restée ouverte est refusée');
		$this->assertStays($eProof, $eImport, NULL, 'déjà importé');
		$this->assertFalse(StatementIgnored::model()->exists(), 'et rien n\'est ignoré');

		$eProofNext = $this->receiveStatement();
		$this->ignore($eProofNext);
		$this->assertIgnored($eProofNext, 'témoin : la même requête passe sur un relevé qui n\'est pas parti');

	}

	/** « Ignorer » reste là où l'import ne peut pas se faire, et fait taire un import refusé, dont il garde la trace. */
	public function testIgnoringAStatementThatCannotBeImported(): void {

		$eProof = $this->receiveStatement();
		$eImport = $this->validate($eProof);

		// Hors de `build()` : le refus vient de la lecture du relevé par la banque, que le cas ne joue pas
		\bank\Import::model()->update($eImport, ['status' => \bank\Import::REFUSED, 'refusal' => \bank\Import::ACCOUNT]);

		$this->assertTrue(str_contains($this->getCard($eProof, \structure\Role::FULL), self::IGNORE), 'import refusé');
		$this->ignore($eProof);
		$this->assertStays($eProof, $eImport, Proof::IGNORED, 'son import refusé reste sur lui');
		$this->assertEquals('', $this->getCard($eProof, \structure\Role::FULL), 'la fiche n\'en dit plus rien');

		$eProofFinal = $this->receiveStatement('releves@autre-banque.example.org');
		Proof::model()->update($eProofFinal, ['bankImportRefusal' => Proof::PAGES]);
		$this->assertTrue(str_contains($this->getCard($eProofFinal, \structure\Role::FULL), self::IGNORE), 'refus définitif');

		$eProofWithoutAccount = $this->receiveStatement('releves@autre-banque.example.org');
		\bank\BankAccount::model()->update($this->eBankAccount, ['status' => \bank\BankAccount::INACTIVE]);
		$card = $this->getCard($eProofWithoutAccount, \structure\Role::FULL);
		$this->assertFalse($this->hasForm($card), 'contrôle du décor : aucun compte à choisir');
		$this->assertTrue(str_contains($card, self::IGNORE), 'sans compte bancaire actif');

	}

	/** Mis à la corbeille avant le passage de la file, puis restauré : la fiche annonce l'import, que la file fait. */
	public function testARestoredStatementGoesBackToTheQueue(): void {

		$this->validate($this->receiveStatement());

		$eProof = $this->receiveStatement();
		$this->trash($eProof);
		$this->treat($eProof);
		$this->assertStays($eProof, new \bank\Import(), NULL, 'contrôle du décor : à la corbeille, la file ne le juge pas');

		$pushed = $this->getPushed([$eProof], function() use($eProof): void {
			ProofLib::restore($this->reload($eProof));
		});

		$this->assertEquals([$eProof['id']], $pushed, 'restauré, il repart dans la file');
		$this->assertTrue(str_contains($this->getCard($eProof, \structure\Role::FULL), self::STARTING), 'la fiche l\'annonce');

		$this->treat($eProof);
		$this->assertLeft($eProof, 'la file le fait partir');

	}

	/** La fiche restée ouverte pendant que le relevé partait : la personne lit pourquoi rien n'est envoyé. */
	public function testAStaleFormSaysTheStatementHasLeft(): void {

		$eProof = $this->receiveStatement();
		$eImport = $this->validate($eProof);

		$action = $this->runPageRolledBack('doBankStatement', 'POST', ['id' => $eProof['id'], 'bankAccount' => $this->eBankAccount['id']], 'proof/proof');

		$this->assertTrue($action instanceof \FailAction, 'le second envoi est refusé par un message');

		if($action instanceof \FailAction === FALSE) {
			return;
		}

		$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);

		$this->assertEquals('proof\Proof::bankStatement.sent', $fail, 'le refus dit que le relevé est parti');
		$this->assertTrue(is_string(AlertUi::getError('Proof::bankStatement.sent')), 'le refus a son texte');
		$this->assertStays($eProof, $eImport, NULL, 'le second envoi');

	}

	/** Qui consulte sans pouvoir envoyer lit que le relevé attend, sans être invité à choisir un compte. */
	public function testTheCardTellsWhoReadsThatTheStatementWaits(): void {

		$eProof = $this->receiveStatement();

		foreach(['avant la file', 'jugé par la file'] as $why) {

			$managed = $this->getCard($eProof, \structure\Role::FULL);
			$this->assertTrue($this->hasForm($managed), $why.' : témoin, qui gère la comptabilité peut l\'importer');
			$this->assertFalse(str_contains($managed, self::WAITING), $why.' : sans être renvoyé à une autre personne');

			$read = $this->getCard($eProof, \structure\Role::LIMITED);
			$this->assertFalse($this->hasForm($read), $why.' : en consultation, pas de choix');
			$this->assertFalse(str_contains($read, self::SENDER), $why.' : ni d\'expéditeur à vérifier');
			$this->assertTrue(str_contains($read, self::WAITING), $why.' : la fiche dit qui peut l\'importer');

			$this->treat($eProof);

		}

	}

	/**
	 * Ce que l'encart demande de vérifier et ce qu'il annonce : l'expéditeur d'un e-mail, échappé, et les prochains relevés
	 * seulement quand l'IBAN désigne un compte. Un dépôt à la main n'a ni l'un ni l'autre.
	 */
	public function testTheCardAsksToCheckTheSenderAndPromisesOnlyWithTheIban(): void {

		$eProofDeposited = $this->depositOk(self::getPdfWithPage(['Releve de compte', 'IBAN '.self::IBAN]), 'releve.pdf');
		$this->setNature($eProofDeposited);

		// Hors de `build()` : l'attente que pose la file quand deux comptes se partagent le relevé, dont le cas ne joue pas l'envoi
		Proof::model()->update($eProofDeposited, ['bankImportRefusal' => Proof::ACCOUNT]);

		foreach([
			[$this->receiveStatement(), TRUE, TRUE, 'e-mail, IBAN reconnu'],
			[$this->receiveStatement(iban: NULL), TRUE, FALSE, 'e-mail, sans IBAN'],
			[$this->receiveStatement(iban: self::IBAN_OTHER), TRUE, FALSE, 'e-mail, IBAN d\'aucun compte'],
			[$eProofDeposited, FALSE, FALSE, 'déposé à la main, IBAN reconnu'],
		] as [$eProof, $hasSender, $hasNext, $why]) {

			$card = $this->getCard($eProof, \structure\Role::FULL);

			$this->assertTrue($this->hasForm($card), $why.' : contrôle du décor, le choix du compte');
			$this->assertEquals($hasSender, str_contains($card, '>'.self::SENDER.'<'), $why.' : l\'adresse de l\'expéditeur');
			$this->assertEquals($hasNext, str_contains($card, self::NEXT), $why.' : ce que l\'import vaut pour les prochains relevés');

		}

		$eProof = $this->receiveStatement();

		// Hors de `build()` : la réception n'écarte pas une adresse qui porte du balisage
		Email::model()->update($this->reload($eProof)['email'], ['fromEmail' => '<i>a</i>@example.org']);

		$this->assertFalse(str_contains($this->getCard($eProof, \structure\Role::FULL), '<i>a</i>'), 'l\'adresse est échappée');

	}

	/** Le compte que la phrase sur les prochains relevés désigne est celui de l'IBAN, que le navigateur compare au choix. */
	public function testThePromiseNamesTheAccountOfTheIban(): void {

		$eBankAccountOther = $this->createAccount(['iban' => self::IBAN_OTHER]);

		foreach([[self::IBAN, $this->eBankAccount], [self::IBAN_OTHER, $eBankAccountOther]] as [$iban, $eBankAccount]) {
			$card = $this->getCard($this->receiveStatement(iban: $iban), \structure\Role::FULL);
			$this->assertTrue(str_contains($card, 'data-proof-statement="'.$eBankAccount['id'].'"'), 'IBAN '.$iban);
		}

	}

	/** Un relevé que la file va importer l'annonce, et rien de tel ne se lit à la corbeille ni sur un fichier effacé. */
	public function testTheCardSaysTheImportWillStart(): void {

		$this->validate($this->receiveStatement());

		$eProof = $this->receiveStatement();
		$eProofOther = $this->receiveStatement(iban: self::IBAN_OTHER);

		foreach([\structure\Role::FULL, \structure\Role::LIMITED] as $role) {
			$this->assertTrue(str_contains($this->getCard($eProof, $role), self::STARTING), 'expéditeur et IBAN validés, rôle '.$role);
		}

		$this->assertFalse(str_contains($this->getCard($eProofOther, \structure\Role::FULL), self::STARTING), 'un autre IBAN attend le geste');

		$this->trash($eProof);
		$this->assertEquals('', $this->getCard($eProof, \structure\Role::FULL), 'à la corbeille');

		Proof::model()->update($eProof, ['status' => Proof::ACTIVE, 'erasedAt' => \Clock::datetime()]);
		$this->assertEquals('', $this->getCard($eProof, \structure\Role::FULL), 'fichier effacé');

	}

	/** Un refus que le même fichier lèverait encore ne propose pas de recommencer, les autres si. */
	public function testAFinalRefusalDoesNotOfferTheImport(): void {

		$eProof = $this->receiveStatement();

		foreach([
			Proof::REAL_SERVICE => FALSE, Proof::TEST => FALSE, Proof::SIZE => FALSE, Proof::FORMAT => FALSE, Proof::LOCKED => FALSE, Proof::PAGES => FALSE,
			Proof::UNREADABLE => TRUE, Proof::FILES => TRUE, Proof::IMPORTED => TRUE,
		] as $refusal => $hasForm) {

			// Hors de `build()` : le refus que pose l'import, dont le cas ne joue pas chaque cause
			Proof::model()->update($eProof, ['bankImportRefusal' => $refusal]);

			$card = $this->getCard($eProof, \structure\Role::FULL);

			$this->assertTrue(str_contains($card, ProofUi::p('bankImportRefusal')->values[$refusal]), $refusal.' : la raison est dite');
			$this->assertEquals($hasForm, $this->hasForm($card), $refusal.' : le choix du compte');

		}

	}

	/** Ce que la fiche dit d'un import suit ce qu'il a écrit : il reste à choisir ou non, et à qui le peut. */
	public function testTheCardFollowsTheImport(): void {

		$eProof = $this->receiveStatement();
		$eImport = $this->validate($eProof);

		$pending = ['1' => ['apiOrder' => 1]];

		foreach([
			[\bank\Import::PROCESSING, [], 'est en cours', FALSE],
			[\bank\Import::FULL, ['imported' => [1], 'pending' => []], 'est importé sur', FALSE],
			[\bank\Import::PARTIAL, ['imported' => [1], 'pending' => $pending], 'Une partie', TRUE],
			[\bank\Import::PARTIAL, ['imported' => [1], 'pending' => []], 'Une partie', FALSE],
			[\bank\Import::PARTIAL, ['imported' => [], 'pending' => $pending], 'Aucune nouvelle opération', TRUE],
			[\bank\Import::NONE, ['imported' => [], 'pending' => []], 'Aucune nouvelle opération', FALSE],
		] as $position => [$status, $result, $expected, $isPending]) {

			// Hors de `build()` : le résultat vient de la lecture du relevé par la banque, que le cas ne joue pas
			\bank\Import::model()->update($eImport, ['status' => $status, 'result' => $result]);

			$why = 'cas '.$position.', '.$status;

			$managed = $this->getCard($eProof, \structure\Role::FULL);
			$this->assertTrue(str_contains($managed, $expected), $why.' : '.$expected);
			$this->assertEquals($isPending, str_contains($managed, 'à importer'), $why.' : ce qui reste à choisir');
			$this->assertFalse($this->hasForm($managed), $why.' : rien à importer de nouveau');

			$this->assertFalse(str_contains($this->getCard($eProof, \structure\Role::LIMITED), 'à importer'), $why.' : en consultation, rien à choisir');

		}

		foreach([\bank\Import::REFUSED => \bank\Import::ACCOUNT, \bank\Import::ERROR => NULL] as $status => $refusal) {
			\bank\Import::model()->update($eImport, ['status' => $status, 'refusal' => $refusal, 'result' => []]);
			$this->assertTrue($this->hasForm($this->getCard($eProof, \structure\Role::FULL)), $status.' : le relevé peut être importé de nouveau');
			$this->assertFalse($this->hasForm($this->getCard($eProof, \structure\Role::LIMITED)), $status.' : pas par qui consulte');
		}

	}

	/** Le geste sur un fichier dont l'import est fini n'annonce pas un import en cours. */
	public function testTheSuccessIsOnlySaidOfAnImportBeingRead(): void {

		$content = self::getPdfWithPage(['Releve de compte '.bin2hex(random_bytes(4)), 'IBAN '.self::IBAN]);
		$eImport = $this->importFile($content);

		// Hors de `build()` : le statut vient de la lecture du relevé par la banque, que le cas ne joue pas
		\bank\Import::model()->update($eImport, ['status' => \bank\Import::FULL]);

		foreach([
			['Proof::bankStatementSent', $this->receiveStatement(), 'un fichier neuf'],
			['', $this->receiveStatement(content: $content), 'un fichier déjà importé'],
		] as [$success, $eProof, $why]) {

			$action = $this->runPage('doBankStatement', 'POST', ['id' => $eProof['id'], 'bankAccount' => $this->eBankAccount['id']], 'proof/proof');

			$this->assertTrue($action instanceof \ReloadAction, $why.' : le geste recharge la fiche');
			$this->assertEquals($success, new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action), $why.' : le message');

			$this->assertEquals($success === '', $this->assertLeft($eProof, $why)->is($eImport), $why.' : contrôle du décor, l\'import rattaché');

		}

	}

	/** À la corbeille, le relevé n'attend plus personne : la fiche ne parle plus de l'envoyer. */
	public function testTheCardOfATrashedStatementDoesNotSayItWaits(): void {

		$eProof = $this->receiveStatement();
		$this->treat($eProof);
		$this->trash($eProof);

		foreach([\structure\Role::FULL, \structure\Role::LIMITED] as $role) {
			$this->assertEquals('', $this->getCard($eProof, $role), 'à la corbeille, rôle '.$role);
		}

	}

	/** Le fichier effacé, il n'y a plus rien à envoyer. */
	public function testTheCardOfAnErasedStatementDoesNotSayItWaits(): void {

		$eProof = $this->receiveStatement();
		$this->treat($eProof);

		// Hors de `build()` : la date que pose la fin de conservation, dont le cas ne joue pas l'attente
		Proof::model()->update($eProof, ['erasedAt' => \Clock::datetime()]);

		foreach([\structure\Role::FULL, \structure\Role::LIMITED] as $role) {
			$this->assertEquals('', $this->getCard($eProof, $role), 'fichier effacé, rôle '.$role);
		}

	}

	/** Sans compte bancaire actif, qui gère la comptabilité n'est pas renvoyé à une autre personne : c'est la sienne. */
	public function testTheCardWithoutAnActiveAccountDoesNotSendTheManagerToSomeoneElse(): void {

		$eProof = $this->receiveStatement();
		$this->treat($eProof);

		// Hors de `build()` : l'état seul compte, le cas ne joue pas la désactivation du compte
		\bank\BankAccount::model()->update($this->eBankAccount, ['status' => \bank\BankAccount::INACTIVE]);

		$managed = $this->getCard($eProof, \structure\Role::FULL);
		$this->assertFalse($this->hasForm($managed), 'contrôle du décor : aucun compte à choisir');
		$this->assertFalse(str_contains($managed, self::WAITING), 'la fiche ne l\'adresse pas à une autre personne');
		$this->assertTrue(str_contains($managed, 'Créez un compte bancaire'), 'elle dit ce qui manque');

		$this->assertTrue(str_contains($this->getCard($eProof, \structure\Role::LIMITED), self::WAITING), 'témoin : en consultation, le relevé attend toujours');

	}

	public function testTheValidationOfAnotherStructureDoesNotCount(): void {

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		if($this->assertDecorPresent($eStructureOther->notEmpty(), 'la structure F2 du décor') === FALSE) {
			return;
		}

		$eUser = \user\ConnectionLib::getOnline();

		try {

			\structure\StructureLib::connectDatabase($eStructureOther);

			// Hors de `build()` : les lignes que laisse un relevé validé, sans jouer la réception dans l'autre structure
			$eEmail = new Email(['messageKey' => sha1(random_bytes(16)), 'fromName' => NULL, 'fromEmail' => self::SENDER, 'subject' => NULL]);
			Email::model()->insert($eEmail);

			$eBankAccountOther = \bank\BankFixtureTest::createBankAccount();

			$eImport = new \bank\Import(['account' => $eBankAccountOther, 'filename' => 'releve.pdf', 'startDate' => NULL, 'endDate' => NULL, 'status' => \bank\Import::PROCESSING, 'source' => \bank\Import::PDF, 'createdBy' => $eUser]);
			\bank\Import::model()->insert($eImport);

			$eProofOther = new Proof([
				'fileName' => 'releve.pdf', 'type' => Proof::PDF, 'size' => 1000, 'retentionDate' => \Clock::date(), 'expiresAt' => \Clock::date(),
				'nature' => Proof::BANK_STATEMENT, 'email' => $eEmail, 'bankImport' => $eImport,
			]);
			Proof::model()->insert($eProofOther);

			$this->assertTrue(BankStatementLib::isSenderValidated($eProofOther, $eBankAccountOther), 'contrôle du décor : l\'adresse est validée dans l\'autre structure');

		} finally {
			\structure\StructureLib::connectDatabase($this->eStructure);
		}

		$eProof = $this->receiveStatement();
		$this->treat($eProof);
		$this->assertWaits($eProof, 'validée dans une autre structure');

	}

	/** Sans le droit de gérer la comptabilité, le geste est refusé et ne valide pas l'adresse. */
	public function testOnlyTheAccountingValidates(): void {

		$eProof = $this->receiveStatement();
		$this->treat($eProof);

		$input = ['id' => $eProof['id'], 'bankAccount' => $this->eBankAccount['id']];

		foreach([\structure\Role::DENIED, \structure\Role::LIMITED] as $role) {

			$this->connectAs($role);
			$action = $this->runPageRolledBack('doBankStatement', 'POST', $input, 'proof/proof');
			$this->connectAuthor();

			$this->assertFalse($action instanceof \ReloadAction, 'refusé au rôle '.$role);

			if($this->assertDecorPresent($this->getTransactionModel()->pdo()->inTransaction(), 'la transaction du test, que le refus de la page laisse ouverte') === FALSE) {
				return;
			}

			$this->assertWaits($eProof, 'geste refusé au rôle '.$role);

		}

		$eProofNext = $this->receiveStatement();
		$this->treat($eProofNext);
		$this->assertWaits($eProofNext, 'l\'adresse n\'est pas validée');

		// Témoin : la même requête passe sous le rôle qui a le droit
		$this->validate($eProof);
		$this->treat($eProofNext);
		$this->assertLeft($eProofNext, 'validée par qui gère la comptabilité');

	}

	/** Le fichier déposé à la main ou par une clé d'API garde sa règle : son IBAN suffit, dès le premier. */
	public function testAManualOrApiDepositDoesNotWait(): void {

		$eProof = $this->depositOk(self::getPdfWithPage(['Releve de compte', 'IBAN '.self::IBAN]), 'releve.pdf');
		$this->setNature($eProof);
		$this->treat($eProof);

		$this->assertLeft($eProof, 'déposé à la main');

		\user\ConnectionLib::setOnline(new \user\User(['id' => \user\UserSetting::$apiUserId]));

		try {
			$eProofApi = $this->depositOk(self::getPdfWithPage(['Releve de compte', 'Par cle API', 'IBAN '.self::IBAN]), 'releve-api.pdf');
		} finally {
			$this->connectAuthor();
		}

		$this->setNature($eProofApi);

		$this->assertTrue($this->reload($eProofApi)->isDepositedByApi(), 'contrôle du décor : déposé par une clé d\'API');

		$this->treat($eProofApi);
		$this->assertLeft($eProofApi, 'déposé par une clé d\'API');

	}

	/** La fiche, par sa page : le compte de l'IBAN est présélectionné, et le relevé attend toujours le geste. */
	public function testTheAccountOfTheIbanIsPreselected(): void {

		$eBankAccountOther = $this->createAccount(['iban' => self::IBAN_OTHER]);
		$eBankAccountConnected = $this->createAccount(['enableBankingIban' => 'FR7630006000011234567890189']);

		foreach([
			[self::IBAN, $this->eBankAccount, 'l\'IBAN du compte'],
			[self::IBAN_OTHER, $eBankAccountOther, 'l\'IBAN d\'un autre compte'],
			['FR76 3000 6000 0112 3456 7890 189', $eBankAccountConnected, 'l\'IBAN de la connexion bancaire'],
		] as [$iban, $eBankAccount, $why]) {

			$eProof = $this->receiveStatement(iban: $iban);
			$this->treat($eProof);

			$action = $this->runPage('index', 'GET', ['id' => (string)$eProof['id']], 'proof/proof');
			$data = \Closure::bind(fn() => $this->data, $action, \ViewAction::class)();

			$card = new \ReflectionMethod(ProofUi::class, 'getBankStatement')->invoke(new ProofUi(), $data->e);

			$this->assertEquals([$eBankAccount['id']], $this->getSelected($card), $why.' : son compte est présélectionné');
			$this->assertFalse(str_contains(BankStatementLib::normalizeIban(strip_tags($card)), BankStatementLib::normalizeIban($iban)), $why.' : l\'IBAN n\'est pas affiché');

			$this->assertWaits($eProof, $why.', la fiche affichée');

		}

	}

	/** Ni l'absence d'IBAN, même avec un seul compte, ni un compte désactivé, ni un PDF qui ne se lit pas ne présélectionne. */
	public function testWithoutAnIbanReadNothingIsPreselected(): void {

		$eProofWithoutFile = $this->receiveStatement();

		// Hors de `build()` : le hash d'un fichier que le stockage aurait perdu
		$eFile = FileLib::getByProof($eProofWithoutFile)->first();
		File::model()->update($eFile, ['hash' => substr_replace($eFile['hash'], 'perdu', 0, 5)]);

		$this->assertTrue(FileLib::getContent(FileLib::getByProof($eProofWithoutFile)->first()) === NULL, 'contrôle du décor : le fichier manque au stockage');

		// Déposé par qui gère la comptabilité, il partirait au seul compte de la structure : la fiche ne s'y fie pas
		$eProofDeposited = $this->depositOk(self::getPdfWithPage(['Releve de compte']), 'releve.pdf');
		$this->setNature($eProofDeposited);

		// Hors de `build()` : l'attente que pose la file quand la structure a plusieurs comptes
		Proof::model()->update($eProofDeposited, ['bankImportRefusal' => Proof::ACCOUNT]);

		$this->assertTrue(BankStatementLib::isDepositedByManager($this->eStructure, $this->reload($eProofDeposited)), 'contrôle du décor : déposé par qui gère la comptabilité');

		foreach([
			[$this->receiveStatement(iban: NULL), 'sans IBAN'],
			[$this->receiveStatement(iban: self::IBAN_OTHER), 'un IBAN d\'aucun compte'],
			[$this->receiveStatement(content: self::getPdfWithPage()), 'sans couche de texte'],
			[$this->receiveStatement(content: self::getPdf()), 'un PDF illisible'],
			[$eProofWithoutFile, 'un fichier perdu'],
			[$eProofDeposited, 'déposé à la main, sans IBAN'],
		] as [$eProof, $why]) {
			$this->assertPreselected($eProof, new \bank\BankAccount(), $why);
		}

		$eProof = $this->receiveStatement();
		$this->assertPreselected($eProof, $this->eBankAccount, 'témoin');

		$this->createAccount(['iban' => self::IBAN_OTHER]);

		// Hors de `build()` : l'état seul compte, le cas ne joue pas la désactivation du compte
		\bank\BankAccount::model()->update($this->eBankAccount, ['status' => \bank\BankAccount::INACTIVE]);

		$this->assertPreselected($eProof, new \bank\BankAccount(), 'son compte désactivé');

	}

	/**
	 * Un même relevé, trop long pour la fiche et lisible dans la borne de la file : la fiche s'ouvre sans compte ni erreur,
	 * et la file le lit encore. Aucune durée ne se compare, le compte trouvé ou non dit laquelle des deux bornes a joué.
	 */
	public function testAStatementTooLongToReadDoesNotHoldTheCard(): void {

		$pdf = self::getPdfSlow('IBAN '.self::IBAN);

		$this->assertEquals(-1, \media\GhostscriptLib::getText($pdf, ProofSetting::STATEMENT_IBAN_TIMEOUT, \bank\BankSetting::IMPORT_PDF_TEXT_LENGTH)['code'], 'contrôle du décor : le relevé ne se lit pas dans la borne de la fiche');

		$eProof = $this->receiveStatement(content: $pdf);

		$this->assertPreselected($eProof, new \bank\BankAccount(), 'trop long à lire');

		$this->validate($this->receiveStatement());

		$this->treat($eProof);
		$this->assertLeft($eProof, 'la file garde sa borne');

	}

	public function testTwoAccountsWithTheIbanPreselectNone(): void {

		$eProof = $this->receiveStatement();
		$this->assertPreselected($eProof, $this->eBankAccount, 'témoin, un seul compte');

		$this->createAccount(['enableBankingIban' => BankStatementLib::normalizeIban(self::IBAN)]);

		$this->assertPreselected($eProof, new \bank\BankAccount(), 'deux comptes portent l\'IBAN');

	}

	/** Refusé par le compte comme le relevé d'un autre, il ne se propose pas de nouveau à ce compte, sauf autre refus. */
	public function testTheAccountThatRefusedTheStatementIsNotPreselected(): void {

		$eBankAccountOther = $this->createAccount(['iban' => self::IBAN_OTHER]);

		$eProof = $this->receiveStatement();
		$eImport = $this->validate($eProof);

		foreach([
			[$this->eBankAccount, \bank\Import::REFUSED, \bank\Import::ACCOUNT, new \bank\BankAccount(), 'refusé par son compte comme celui d\'un autre'],
			[$eBankAccountOther, \bank\Import::REFUSED, \bank\Import::ACCOUNT, $this->eBankAccount, 'refusé par un autre compte'],
			[$this->eBankAccount, \bank\Import::REFUSED, \bank\Import::UNREADABLE, $this->eBankAccount, 'refusé parce qu\'il est illisible'],
			[$this->eBankAccount, \bank\Import::ERROR, NULL, $this->eBankAccount, 'en erreur'],
		] as [$eBankAccount, $status, $refusal, $eBankAccountExpected, $why]) {

			// Hors de `build()` : le statut vient de la lecture du relevé par la banque, que le cas ne joue pas
			\bank\Import::model()->update($eImport, ['account' => $eBankAccount, 'status' => $status, 'refusal' => $refusal]);

			$this->assertPreselected($eProof, $eBankAccountExpected, $why);

		}

		\bank\Import::model()->update($eImport, ['account' => $this->eBankAccount, 'status' => \bank\Import::NONE, 'refusal' => NULL]);
		$this->deleteImport($eImport);

		$this->assertPreselected($eProof, $this->eBankAccount, 'son import supprimé');

	}

	/** Le PDF ne se lit que pour le choix du compte : ni en consultation, ni à la corbeille, ni effacé, ni parti. */
	public function testTheIbanIsOnlyReadForTheChoice(): void {

		$eProof = $this->receiveStatement();

		$this->assertTrue($this->fill($eProof)['eBankAccountIban']->is($this->eBankAccount), 'témoin : lu pour qui gère la comptabilité');

		$eProofRead = $this->reload($eProof);
		BankStatementLib::fillProof($eProofRead, FALSE);
		$this->assertTrue($eProofRead['eBankAccountIban']->empty(), 'en consultation');

		$eProofTrashed = $this->receiveStatement();
		$this->trash($eProofTrashed);
		$this->assertTrue($this->fill($eProofTrashed)['eBankAccountIban']->empty(), 'à la corbeille');

		$eProofErased = $this->receiveStatement();

		// Hors de `build()` : la date que pose la fin de conservation, dont le cas ne joue pas l'attente
		Proof::model()->update($eProofErased, ['erasedAt' => \Clock::datetime()]);
		$this->assertTrue($this->fill($eProofErased)['eBankAccountIban']->empty(), 'fichier effacé');

		$this->validate($eProof);
		$this->assertTrue($this->fill($eProof)['eBankAccountIban']->empty(), 'parti dans un import');

	}

	private function createAccount(array $values): \bank\BankAccount {

		$eBankAccount = \bank\BankFixtureTest::createBankAccount();

		// Hors de `build()`, qui demanderait le BIC d'une demande de remboursement et refuserait un IBAN déjà pris
		\bank\BankAccount::model()->update($eBankAccount, array_map(BankStatementLib::normalizeIban(...), $values));

		return $eBankAccount;

	}

	/** Les comptes que la liste de la fiche présélectionne, NULL sans liste. */
	private function getSelected(string $card): ?array {

		if(str_contains($card, 'name="bankAccount"') === FALSE) {
			return NULL;
		}

		preg_match_all('/<option value="(\d+)" selected="selected"/', $card, $matches);

		return array_map(intval(...), $matches[1]);

	}

	/** Le compte présélectionné sur la fiche de qui gère la comptabilité, vide quand la liste s'ouvre sur « Choisir ». */
	private function assertPreselected(Proof $eProof, \bank\BankAccount $eBankAccount, string $why): void {

		$this->assertEquals($eBankAccount->empty() ? [] : [$eBankAccount['id']], $this->getSelected($this->getCard($eProof, \structure\Role::FULL)), $why.' : compte présélectionné');

	}

	/**
	 * Un PDF de deux kilo-octets que Ghostscript met une quinzaine de secondes à lire (mesuré le 2026-12-23), entre les
	 * trois de la fiche et les soixante de la file : sa page appelle un formulaire, qui en appelle dix-huit fois un autre,
	 * sur cinq niveaux.
	 */
	private static function getPdfSlow(string $line): string {

		$getStream = fn(string $dictionary, string $stream): string => '<< '.$dictionary.' /Length '.strlen($stream).' >>'."\n".'stream'."\n".$stream."\n".'endstream';

		$objects = [
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> /XObject << /X 6 0 R >> >> /Contents 4 0 R >>',
			$getStream('', 'BT /F1 11 Tf 50 780 Td ('.$line.') Tj ET /X Do'),
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
		];

		for($level = 0; $level < 5; $level++) {
			$objects[] = $getStream('/Type /XObject /Subtype /Form /BBox [0 0 595 842] /Resources << /XObject << /X '.(count($objects) + 2).' 0 R >> >>', str_repeat('/X Do ', 18));
		}

		$objects[] = $getStream('/Type /XObject /Subtype /Form /BBox [0 0 595 842]', str_repeat('q Q ', 10));

		$pdf = '%PDF-1.4'."\n".'% releve '.bin2hex(random_bytes(16))."\n";
		$offsets = '';

		foreach($objects as $position => $object) {
			$offsets .= sprintf('%010d 00000 n ', strlen($pdf))."\n";
			$pdf .= ($position + 1).' 0 obj'."\n".$object."\n".'endobj'."\n";
		}

		$size = count($objects) + 1;

		return $pdf.'xref'."\n".'0 '.$size."\n".'0000000000 65535 f '."\n".$offsets.'trailer << /Size '.$size.' /Root 1 0 R >>'."\n".'startxref'."\n".strlen($pdf)."\n".'%%EOF';

	}

	/** Le fichier importé dans la banque sans justificatif ni personne en ligne. */
	private function importFile(string $content): \bank\Import {

		$filepath = tempnam(sys_get_temp_dir(), 'pdf');
		file_put_contents($filepath, $content);

		\user\ConnectionLib::setOnline(new \user\User());

		try {
			return \bank\ImportLib::importStatement($this->eStructure, $this->eBankAccount, $filepath, 'releve.pdf');
		} finally {
			unlink($filepath);
			$this->connectAuthor();
		}

	}

	/** Un relevé reçu par la réception des e-mails, puis lu comme un relevé. Chaque relevé est un fichier différent. */
	private function receiveStatement(string $sender = self::SENDER, ?string $iban = self::IBAN, ?string $content = NULL, array $item = []): Proof {

		$lines = ['Releve de compte '.bin2hex(random_bytes(4))];

		if($iban !== NULL) {
			$lines[] = 'IBAN '.$iban;
		}

		$emails = $this->receive(
			$this->getPayload('email-attachment', ['From' => ['Name' => 'Banque du décor', 'Address' => $sender]] + $item),
			[self::TOKEN => $content ?? self::getPdfWithPage($lines)]
		);

		$eProof = ($emails === []) ? new Proof() : $emails[0]['cProof']->first();

		if($eProof === NULL or $eProof->empty()) {
			throw new \Exception('le relevé du décor n\'a pas été reçu');
		}

		$this->setNature($eProof);

		return $this->reload($eProof);

	}

	/** Le chemin d'une lecture, sans `build()` : le cas pose la nature que la lecture aurait trouvée. */
	private function setNature(Proof $eProof): void {

		$eProof['reading'] = Proof::READ;
		$eProof['nature'] = Proof::BANK_STATEMENT;

		ProofLib::update($eProof, ['reading', 'nature']);

	}

	/** La tâche de la file servie comme le cron la sert, sans personne en ligne. */
	private function treat(Proof $eProof): void {

		\user\ConnectionLib::setOnline(new \user\User());

		try {
			\queue\QueueLib::getConsumer(BankStatementLib::TREAT)(new \queue\Task(['reference' => $this->eStructure['id'], 'element' => $eProof['id']]));
		} finally {
			$this->connectAuthor();
		}

	}

	/** « Valider », par la page, sous un membre qui gère la comptabilité, sur le compte du décor à défaut d'un autre. */
	private function validate(Proof $eProof, \bank\BankAccount $eBankAccount = new \bank\BankAccount()): \bank\Import {

		$eBankAccount = $eBankAccount->empty() ? $this->eBankAccount : $eBankAccount;

		$action = $this->runPage('doBankStatement', 'POST', ['id' => $eProof['id'], 'bankAccount' => $eBankAccount['id']], 'proof/proof');

		if($action instanceof \ReloadAction === FALSE) {
			throw new \Exception('« Valider » a été refusé');
		}

		return $this->assertLeft($eProof, 'importé par le geste', $eBankAccount);

	}

	/** Un relevé du compte du décor, dont une opération cite un autre IBAN. */
	private function getPdfWithTwoIbans(): string {
		return self::getPdfWithPage(['Releve '.bin2hex(random_bytes(4)), 'IBAN '.self::IBAN, 'Virement vers '.self::IBAN_OTHER]);
	}

	/** « Ignorer », par la page, sous un membre qui gère la comptabilité. */
	private function ignore(Proof $eProof): void {

		$action = $this->runPage('doIgnoreBankStatement', 'POST', ['id' => $eProof['id']], 'proof/proof');

		if($action instanceof \ReloadAction === FALSE) {
			throw new \Exception('« Ignorer » a été refusé');
		}

	}

	/**
	 * Les relevés que le geste pousse dans la file, parmi ceux du cas. La file vit dans la base commune, et l'import y
	 * pousse aussi sa lecture : tout ce que le geste y a mis s'efface.
	 */
	private function getPushed(array $proofs, \Closure $gesture): array {

		$elements = array_column(array_map(fn(Proof $eProof) => ['id' => $eProof['id']], $proofs), 'id');

		\queue\QueueLib::setDiscard(FALSE);

		try {

			$eImport = $gesture();

			$pushed = \queue\TaskLib::getByElements($this->eStructure['id'], BankStatementLib::TREAT, $elements)->getColumn('element');

		} finally {

			\queue\QueueLib::setDiscard(TRUE);

			\queue\Task::model()
				->whereReference($this->eStructure['id'])
				->whereAction(BankStatementLib::TREAT)
				->whereElement('IN', $elements)
				->delete();

			if(isset($eImport)) {

				\queue\Task::model()
					->whereReference($this->eStructure['id'])
					->whereAction(\bank\StatementReadLib::TREAT)
					->whereElement($eImport['id'])
					->delete();

			}

		}

		return array_values($pushed);

	}

	/** L'import en lecture ne se supprime pas : une lecture sans opération le conclut, hors de `build()`. */
	private function deleteImport(\bank\Import $eImport): void {

		\bank\Import::model()->update($eImport, ['status' => \bank\Import::NONE, 'result' => ['coveredBy' => [], 'pending' => []]]);
		\bank\ImportLib::delete(\bank\ImportLib::getById($eImport['id']));

		$this->assertFalse(\bank\Import::model()->whereId($eImport)->exists(), 'contrôle du décor : l\'import est supprimé');

	}

	/** Le geste de la comptabilité, sur une offre qui garde les justificatifs supprimés, sans `build()`. */
	private function trash(Proof $eProof): void {
		Proof::model()->update($eProof, ['status' => Proof::DELETED, 'deletedAt' => \Clock::datetime()]);
	}

	/** Ce que la fiche dit du relevé à un membre de ce rôle, dans l'ordre où la page la remplit. */
	private function getCard(Proof $eProof, string $role, bool $reopen = FALSE): string {

		$eProof = $this->reload($eProof);

		$this->connectAs($role);

		try {

			BankStatementLib::fillProof($eProof, $this->eStructure->canManageAccounting(), reopen: $reopen);

			if($eProof['email']->notEmpty()) {
				$eProof['email'] = EmailLib::getById($eProof['email']['id'], ['fromEmail']);
			}

			return new \ReflectionMethod(ProofUi::class, 'getBankStatement')->invoke(new ProofUi(), $eProof);

		} finally {
			$this->connectAuthor();
		}

	}

	/** « Importer le relevé » parmi les gestes de la fiche, que les autres propriétés du justificatif ne changent pas. */
	private function hasImportGesture(Proof $eProof, string $role): bool {

		$eProof = ProofLib::getById($eProof['id'], Proof::getSelection());
		ProofLib::fillLinks(new \Collection([$eProof]));
		ProofLib::fillVatRequired(new \Collection([$eProof]));
		ProofLib::fillDocumented(new \Collection([$eProof]));
		$eProof['eOperationDocumented'] = new \journal\Operation();
		$eProof['isWritable'] = FALSE;

		$this->connectAs($role);

		try {

			BankStatementLib::fillProof($eProof, $this->eStructure->canManageAccounting());

			return array_key_exists('statement', new ProofUi()->getGestures($eProof, TRUE, 'proof'));

		} finally {
			$this->connectAuthor();
		}

	}

	private function hasForm(string $card): bool {
		return str_contains($card, 'name="bankAccount"');
	}

	private function fill(Proof $eProof): Proof {

		$eProof = $this->reload($eProof);
		BankStatementLib::fillProof($eProof, TRUE);

		return $eProof;

	}

	/** Rien n'est écrit sur l'import que porte le relevé, ni sur ce qui l'a retenu. */
	private function assertStays(Proof $eProof, \bank\Import $eImport, ?string $refusal, string $why): void {

		$eProof = $this->reload($eProof);

		$this->assertEquals($eImport['id'] ?? NULL, $eProof['bankImport']['id'] ?? NULL, $why.' : le même import');
		$this->assertEquals($refusal, $eProof['bankImportRefusal'], $why.' : le même refus');

	}

	private function assertIgnored(Proof $eProof, string $why): void {

		$this->assertStays($eProof, new \bank\Import(), Proof::IGNORED, $why);
		$this->assertEquals('', $this->getCard($eProof, \structure\Role::FULL), $why.' : la fiche ne propose plus l\'import');
		$this->assertEquals('', $this->getCard($eProof, \structure\Role::LIMITED), $why.' : ni rien à qui consulte');

	}

	private function assertWaits(Proof $eProof, string $why): void {

		$eProof = $this->reload($eProof);

		$this->assertTrue($eProof['bankImport']->empty(), $why.' : rien n\'est parti');
		$this->assertEquals(Proof::ACCOUNT, $eProof['bankImportRefusal'], $why.' : le relevé attend le choix du compte');

	}

	private function assertLeft(Proof $eProof, string $why, \bank\BankAccount $eBankAccount = new \bank\BankAccount()): \bank\Import {

		$eProof = $this->reload($eProof);

		$this->assertTrue($eProof['bankImport']->notEmpty(), $why.' : un import est né');

		if($eProof['bankImport']->empty()) {
			return new \bank\Import();
		}

		$eImport = \bank\ImportLib::getById($eProof['bankImport']['id']);

		if($eImport['hash'] !== NULL) {
			$this->hashes[] = $eImport['hash'];
		}

		$this->assertTrue($eImport['account']->is($eBankAccount->empty() ? $this->eBankAccount : $eBankAccount), $why.' : au compte attendu');
		$this->assertTrue(BankStatementLib::isSent($eProof), $why.' : il est parti');

		return $eImport;

	}

}
?>
