<?php
namespace amap;

/**
 * Deux envois simultanés des gestes qui écrivent une adhésion ou une demande d'adhésion sur une garde
 * lue avant leur transaction : le renouvellement du bureau (`MembershipLib::renewCollection()`), le
 * formulaire public (`MembershipRequestLib::create()`) et l'acceptation d'une demande
 * (`MembershipRequestLib::accept()`). Chacun attend le verrou de l'AMAP avant de relire ce qui le
 * garde, et le second envoi voit donc ce que le premier a validé.
 *
 * La course est réelle (`assertWaitsForTheLock()`) : un processus à part tient le verrou de l'AMAP
 * semée, la seule ligne qu'il voit hors de la transaction du test.
 *
 * Lancement : dev/test package=amap file=MembershipLock
 */
class MembershipLockTest extends MembershipRequestFixtureTest {

	/**
	 * Le renouvellement attend le verrou de l'AMAP, puis rejuge `renewable` : un second envoi du même
	 * lot trouve le renouvellement du premier et s'arrête, sans seconde cotisation.
	 */
	public function testRenewCollectionWaitsForTheAmapLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareMembership();
		$eCustomer = $this->createCustomer($eStructure, 'Renée', '');

		$endAt = date('Y-m-d', strtotime(\Clock::date().' + 9 days'));

		// Par le Lib et non par le panneau du bureau : `createOffice()` prendrait le verrou de l'AMAP dans
		// la transaction du test, qui le garderait jusqu'à la fin de la méthode. Sans `build()`, qui
		// vérifierait le tarif et la période que le décor pose lui-même.
		$eMembership = MembershipLib::getNew($eStructure, $eCustomer);
		$eMembership->merge([
			'priceName' => MembershipPriceUi::getNameDefault(),
			'amount' => 25.0,
			'startAt' => date('Y-m-d', strtotime($endAt.' - 1 year + 1 day')),
			'endAt' => $endAt,
			'status' => Membership::VALID,
			'source' => Membership::OFFICE
		]);

		MembershipLib::create($eMembership);

		$this->assertWaitsForTheLock(
			'\\amap\\DistributionLib::lockAmap(new \\structure\\Structure([\'id\' => '.$this->amap.']));',
			fn() => $this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRenewCollection', ['ids' => [$eCustomer['id']]]), 'témoin : le renouvellement passe après l\'attente'),
			'le renouvellement n\'attend pas le verrou de l\'AMAP'
		);

		$this->assertEquals(2, $this->countMemberships($eCustomer), 'témoin : le renouvellement écrit une adhésion');

		$this->assertEquals([\FailAction::class, 'amap\\Membership::renewCollection'], $this->executePage('amap/customer:doRenewCollection', ['ids' => [$eCustomer['id']]]), 'le second envoi renouvelle de nouveau');
		$this->assertEquals(2, $this->countMemberships($eCustomer), 'le second envoi écrit une seconde adhésion');

	}

	/**
	 * Le formulaire public attend le verrou de l'AMAP avant de relire la file de l'adresse : un second
	 * envoi relit la demande du premier et n'en écrit pas une autre.
	 */
	public function testCreateRequestWaitsForTheAmapLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], amount: 25.0, emailForm: TRUE);

		$input = $this->input(['email' => 'zztest.verrou@example.org']);

		$this->assertWaitsForTheLock(
			'\\amap\\DistributionLib::lockAmap(new \\structure\\Structure([\'id\' => '.$this->amap.']));',
			fn() => $this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $input), 'témoin : la demande est reçue après l\'attente'),
			'le formulaire n\'attend pas le verrou de l\'AMAP'
		);

		$this->assertEquals(1, $this->countWaiting($eStructure, $input['email']), 'témoin : la demande s\'écrit');

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $input), 'le second envoi est refusé');
		$this->assertEquals(1, $this->countWaiting($eStructure, $input['email']), 'le second envoi écrit une seconde demande en attente');

	}

	/**
	 * L'acceptation d'une demande attend le verrou de l'AMAP avant de relire les adhésions du foyer :
	 * celle qu'elle écrit suit ce que le bureau a validé pendant l'attente. Elle attendait déjà ce
	 * verrou plus loin, à l'écriture de la cotisation, après avoir lu la date de début : c'est donc
	 * l'instruction qui attend qui se juge (`assertFirstWaitIsTheAmapLock()`), pas l'attente seule.
	 */
	public function testAcceptRequestWaitsForTheAmapLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->prepareMembership();
		$eConfiguration = $this->configure($eStructure, features: ['form', 'membership'], fields: [], amount: 25.0);

		// Par `createConfirmed()` et non par le formulaire : `create()` prendrait le verrou de l'AMAP dans
		// la transaction du test. Sans `build()`, qui jugerait l'identité que le décor pose lui-même.
		$eMembershipRequest = new MembershipRequest([
			'amap' => $eStructure,
			'firstName' => 'Aline',
			'lastName' => 'zzTest D3',
			'email' => 'zztest.aline.verrou@example.org',
			'phone' => '0639980001',
			'fields' => [],
			'contracts' => NULL,
			'membershipAsked' => TRUE,
			'priceName' => MembershipPriceUi::getNameDefault(),
			'method' => new \payment\Method(),
			'eConfiguration' => $eConfiguration
		]);

		MembershipRequestLib::createConfirmed($eMembershipRequest);

		$this->assertFirstWaitIsTheAmapLock(
			fn() => $this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => (string)$eMembershipRequest['amount']]), 'témoin : le bureau accepte après l\'attente'),
			'l\'acceptation lit avant d\'attendre le verrou de l\'AMAP'
		);

		$this->assertEquals(MembershipRequest::ACCEPTED, MembershipRequestLib::getById($eMembershipRequest['id'])['status'], 'témoin : la demande est acceptée');
		$this->assertEquals([\FailAction::class, 'MembershipRequest::status.answered'], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => (string)$eMembershipRequest['amount']]), 'le second envoi accepte de nouveau');

	}

	/**
	 * L'adhésion de l'AMAP semée, à 25 € réglés en chèque ou en espèces, renouvelée à la date
	 * anniversaire. La ligne de la structure ne s'écrit pas : la transaction du test la tiendrait, et
	 * le processus à part n'en prendrait jamais le verrou.
	 */
	private function prepareMembership(): \structure\Structure {

		$eStructure = $this->getStructure($this->amap);

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);

		if($eConfiguration['membershipProduct']->empty()) {
			$eConfiguration['membershipProduct'] = ConfigurationLib::createMembershipProduct($eStructure, $eStructure->conf(\selling\Configuration::class)['defaultVat']);
		}

		$eConfiguration['features'] = ['membership'];
		$eConfiguration['membershipRenewAt'] = Configuration::ANNIVERSARY;
		$eConfiguration['membershipRenewDate'] = NULL;
		$eConfiguration['membershipMethods'] = [
			\payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK)['id'],
			\payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CASH)['id']
		];

		Configuration::model()
			->select(['features', 'membershipRenewAt', 'membershipRenewDate', 'membershipProduct', 'membershipMethods'])
			->update($eConfiguration);

		$this->setMembershipPrice($eStructure, 25.0);

		$this->forgetSeed();

		return $this->getStructure($this->amap);

	}

	/**
	 * La première instruction du test qui attend le verrou de l'AMAP, quand un processus à part le
	 * tient, est la relecture de l'AMAP elle-même (`DistributionLib::lockAmap()`) : rien ne s'est lu
	 * avant. Le processus à part relève l'instruction de la connexion du test qui attend un de ses
	 * verrous (`performance_schema.data_lock_waits`, son texte dans `events_statements_current`,
	 * `innodb_trx.trx_query` le rendant parfois nul), puis défait sa transaction au bout de trois
	 * secondes.
	 *
	 * Le processus à part se lance par `spawnRace()`, comme dans `assertWaitsForTheLock()`.
	 */
	private function assertFirstWaitIsTheAmapLock(\Closure $waiting, string $message): void {

		// La connexion qui attendra : celle de la transaction du test.
		$rs = \structure\Structure::model()->pdo()->select('SELECT CONNECTION_ID() AS thread');
		$thread = (int)$rs->fetch()['thread'];
		$rs->closeCursor();

		$spawned = $this->spawnRace(
			'\\amap\\Distribution::model()->beginTransaction();'
			.'\\amap\\DistributionLib::lockAmap(new \\structure\\Structure([\'id\' => '.$this->amap.']));'
			.'echo "LOCKED\\n";'
			.'$end = microtime(TRUE) + 3;'
			.'$query = NULL;'
			.'while(microtime(TRUE) < $end) {'
			.'	if($query === NULL) {'
			.'		$rs = \\structure\\Structure::model()->pdo()->select("SELECT s.SQL_TEXT AS trx_query FROM performance_schema.data_lock_waits w JOIN information_schema.innodb_trx t ON t.trx_id = w.REQUESTING_ENGINE_TRANSACTION_ID JOIN performance_schema.events_statements_current s ON s.THREAD_ID = w.REQUESTING_THREAD_ID WHERE t.trx_mysql_thread_id = '.$thread.' AND s.SQL_TEXT IS NOT NULL LIMIT 1");'
			.'		$row = $rs->fetch();'
			.'		$rs->closeCursor();'
			.'		$query = ($row === FALSE) ? NULL : $row["trx_query"];'
			.'	}'
			.'	usleep(50000);'
			.'}'
			.'echo "WAITING:", base64_encode((string)$query), "\\n";'
			.'\\amap\\Distribution::model()->rollBack();'
		);

		$read = [$spawned[1][1]];
		$write = $except = NULL;

		$locked = (stream_select($read, $write, $except, 10) === 1) ? fgets($spawned[1][1]) : '';

		if($locked === "LOCKED\n") {
			$waiting();
		} else {
			proc_terminate($spawned[0]);
		}

		$output = $this->finishRace($spawned);

		if($locked !== "LOCKED\n") {
			$this->assertTrue(FALSE, $message.', le processus à part ne prend pas le verrou : '.$locked.$output);
			return;
		}

		// Le texte que relève le serveur garde les blancs de la requête, que `findLockOn()` attend ramenés à un espace,
		// comme dans une capture
		$query = preg_match('/WAITING:([A-Za-z0-9+\/=]*)/', $output, $match) ? trim(preg_replace('/\s+/', ' ', base64_decode($match[1]))) : '';

		$this->assertTrue($query !== '', $message.', aucune lecture n\'attend le verrou tenu à part');
		$this->assertTrue($this->isLock($query, \structure\Structure::model()), $message.' : '.$query);

	}

	private function countMemberships(\selling\Customer $eCustomer): int {

		return Membership::model()
			->whereCustomer($eCustomer)
			->whereStatus('!=', Membership::CANCELED)
			->count();

	}

	private function countWaiting(\structure\Structure $eStructure, string $email): int {

		return MembershipRequest::model()
			->whereAmap($eStructure)
			->whereEmail($email)
			->whereStatus(MembershipRequest::WAITING)
			->count();

	}

}
?>
