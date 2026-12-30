<?php
namespace amap;

/**
 * Ce que le bureau laisse sans suite en fermant son AMAP, que le panneau lui dit avant (`CloseLib::fillRemoves()`,
 * `\structure\StructureAmapUi::breakClose()`), et ce que lit après la personne qui attendait sa réponse.
 *
 * Ce qui s'y prouve :
 * 1. une cotisation due compte pour ce qu'il en reste, celle d'un ancien adhérent comprise, et une cotisation
 *    réglée ne compte pas ;
 * 2. une demande compte quand le bureau la voit : confirmée, et sans réponse ;
 * 3. une campagne compte quand elle partirait encore : programmée, de cette AMAP, à venir ou en retard de
 *    quelques heures, jamais celle que la passe d'envoi a laissé passer ;
 * 4. rien de cela ne retient l'AMAP, et une ligne sans contenu n'est pas écrite ;
 * 5. l'AMAP fermée, la carte de la demande le dit et ne propose plus d'entrer, demande acceptée comprise.
 *
 * Décor : `MembershipDueFixtureTest`, une cotisation à 15 €, sans contrat ni livraison.
 *
 * Lancement : dev/test package=amap file=CloseLeft
 */
class CloseLeftTest extends MembershipDueFixtureTest {

	public function testAnAmapWithNothingLeftReadsNoneOfTheLines(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Adhésion' => 15.0], [\payment\MethodLib::CHECK]);

		$text = $this->panel($eStructure);

		$this->assertTrue(str_contains($text, 'Une AMAP fermée ne peut pas être rouverte.'), 'le panneau ne dit pas que la fermeture est définitive : '.$text);

		foreach(['cotisation', 'demande', 'campagne'] as $word) {
			$this->assertFalse(str_contains($text, $word), 'le panneau parle de '.$word.' sans qu\'il y en ait : '.$text);
		}

	}

	public function testTheWeighSaysWhatTheBureauLeavesBehind(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Adhésion' => 15.0], [\payment\MethodLib::CHECK]);
		$eMethodCheck = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);
		$year = [\Clock::date(), $this->shift('+1 year')];

		$this->pay($this->adhere($eStructure, 'Noé', 'Adhésion', ...$year, eMethod: $eMethodCheck));
		$this->payPartly($this->adhere($eStructure, 'Léa', 'Adhésion', ...$year, eMethod: $eMethodCheck), $eMethodCheck, 5.0);

		$this->assertEquals([1, 10.0], $this->memberships($eStructure), 'une cotisation réglée en partie ne compte pas pour ce qu\'il en reste');
		$this->assertTrue(str_contains($this->panel($eStructure), 'Vous ne pourrez plus noter le règlement de la cotisation encore due, 10,00 €.'), 'le panneau ne dit pas la cotisation due : '.$this->panel($eStructure));

		$eMembershipGone = $this->adhere($eStructure, 'Inès', 'Adhésion', ...$year, eMethod: $eMethodCheck);

		// Sans `build()` : la sortie d'un adhérent annule ou garde sa cotisation au choix du bureau, et le test veut
		// la fiche d'un ancien adhérent qui la doit encore
		\selling\Customer::model()->update($eMembershipGone['customer'], ['status' => \selling\Customer::INACTIVE]);

		$this->assertEquals([2, 25.0], $this->memberships($eStructure), 'la cotisation d\'un ancien adhérent manque');
		$this->assertTrue(str_contains($this->panel($eStructure), 'Vous ne pourrez plus noter le règlement des 2 cotisations encore dues, 25,00 € au total.'), 'le panneau ne dit pas les deux cotisations : '.$this->panel($eStructure));

		$method = ['method' => (string)$eMethodCheck['id']];

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input(['email' => 'zztest-fermeture-1@example.org'] + $method)), 'témoin : la demande n\'est pas reçue');
		$this->assertEquals(0, $this->removes($eStructure)['requests'], 'une demande dont l\'adresse n\'est pas confirmée compte, alors que le bureau ne la voit pas');

		$this->confirm($this->lastRequest($eStructure));
		$this->assertEquals(1, $this->removes($eStructure)['requests'], 'la demande confirmée ne compte pas');
		$this->assertTrue(str_contains($this->panel($eStructure), 'Vous ne pourrez plus répondre à la demande d\'adhésion en attente.'), 'le panneau ne dit pas la demande : '.$this->panel($eStructure));

		$eMembershipRequestRefused = $this->receive($eStructure, ['email' => 'zztest-fermeture-2@example.org'] + $method);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doRefuse', ['id' => $eMembershipRequestRefused['id'], 'message' => '']), 'témoin : la demande n\'est pas refusée');
		$this->assertEquals(1, $this->removes($eStructure)['requests'], 'une demande refusée compte encore');

		$tomorrow = date('Y-m-d H:i:s', \Clock::timestamp() + 86400);

		$this->campaign($eStructure, \selling\Campaign::SENT, $tomorrow);
		$this->campaign($eStructure, \selling\Campaign::CONFIRMED, date('Y-m-d H:i:s', \Clock::timestamp() - 3 * 86400));
		$this->campaign($this->getStructure($this->structureFirst), \selling\Campaign::CONFIRMED, $tomorrow);
		$this->assertEquals(0, $this->removes($eStructure)['campaigns'], 'une campagne partie, dépassée ou d\'une autre structure compte');

		$this->campaign($eStructure, \selling\Campaign::CONFIRMED, $tomorrow);
		$this->assertTrue(str_contains($this->panel($eStructure), 'La campagne programmée ne partira pas.'), 'le panneau ne dit pas la campagne : '.$this->panel($eStructure));

		$this->campaign($eStructure, \selling\Campaign::CONFIRMED, date('Y-m-d H:i:s', \Clock::timestamp() - 7200));
		$this->assertTrue(str_contains($this->panel($eStructure), 'Les 2 campagnes programmées ne partiront pas.'), 'le panneau ne compte pas les campagnes : '.$this->panel($eStructure));

	}

	public function testTheRequestCardSaysTheAmapIsClosed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Adhésion' => 15.0], [\payment\MethodLib::CHECK]);

		$eMembershipRequest = $this->receive($eStructure, [
			'email' => self::EMAIL_EMPLOYEE,
			'method' => (string)\payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK)['id']
		]);

		$this->assertTrue(str_contains($this->card(), 'le bureau ne l\'a pas encore acceptée'), 'témoin : la demande en attente ne se lit pas : '.$this->card());

		$this->setStatus($eStructure, \structure\Structure::CLOSED);
		$this->assertTrue(str_contains($this->card(), 'L\'AMAP est fermée et ne prend plus d\'adhésion.'), 'la carte ne dit pas que l\'AMAP est fermée : '.$this->card());
		$this->assertFalse(str_contains($this->card(), 'pas encore'), 'la carte laisse attendre une réponse d\'une AMAP fermée : '.$this->card());

		// Sans `build()` : l'état d'une demande acceptée dont l'adhérent n'est pas encore entré, sur une fiche sans compte
		$this->setStatus($eStructure, \structure\Structure::ACTIVE);
		MembershipRequest::model()->update($eMembershipRequest, ['status' => MembershipRequest::ACCEPTED, 'customer' => $this->createCustomer($eStructure, 'Zoé', '')]);

		$this->assertTrue(str_contains($this->card(), HomeUi::urlEnter($eStructure)), 'témoin : une demande acceptée ne propose pas d\'entrer : '.$this->card());

		$this->setStatus($eStructure, \structure\Structure::CLOSED);
		$this->assertFalse(str_contains($this->card(), HomeUi::urlEnter($eStructure)), 'la carte propose d\'entrer dans une AMAP fermée : '.$this->card());
		$this->assertTrue(str_contains($this->card(), 'L\'AMAP est fermée et ne prend plus d\'adhésion.'), 'la carte d\'une demande acceptée ne dit pas que l\'AMAP est fermée : '.$this->card());

	}

	private function card(): string {
		return html_entity_decode(new HomeUi()->getRequests(MembershipRequestLib::getByUser($this->getUser($this->userEmployee))), ENT_QUOTES);
	}

	private function removes(\structure\Structure $eStructure): array {

		CloseLib::fillRemoves($eStructure);

		return $eStructure['amapCloseRemoves'];

	}

	private function memberships(\structure\Structure $eStructure): array {

		$removes = $this->removes($eStructure);

		return [$removes['memberships'], $removes['membershipsAmount']];

	}

	/** Le panneau que la route ouvre au bureau, bouton compris : ce qu'il y lit d'un seul tenant. */
	private function panel(\structure\Structure $eStructure): string {

		$data = new \stdClass();
		$this->executePageAction('structure/structure:breakClose', ['id' => $eStructure['id']], 'GET', $data);

		$panel = new \structure\StructureAmapUi()->breakClose($data->e);

		$this->assertTrue(str_contains($panel->footer, 'doClose'), 'le panneau ne propose pas de fermer');

		return preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($panel->body), ENT_QUOTES)));

	}

	/** Sans `build()` : le formulaire refuse une date passée et un envoi déjà parti, que le test veut exactement. */
	private function campaign(\structure\Structure $eStructure, string $status, string $scheduledAt): void {

		$eCampaign = new \selling\Campaign([
			'structure' => $eStructure,
			'source' => NULL,
			'to' => [],
			'subject' => 'zzTest fermeture',
			'content' => '<p>Bonjour</p>',
			'scheduled' => 1,
			'scheduledAt' => $scheduledAt,
			'status' => $status
		]);

		\selling\Campaign::model()->insert($eCampaign);

	}

	/** En direct, comme `amap\SubscriptionAmapClosedTest` : `StructureLib::close()` est le geste d'un écran. */
	private function setStatus(\structure\Structure $eStructure, string $status): void {
		\structure\Structure::model()->update($eStructure, ['status' => $status]);
	}

}
