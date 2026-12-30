<?php
namespace quotation;

require_once __DIR__.'/ResponseRoute.t.php';

/**
 * L'adresse que les e-mails d'une collecte donnent à une ferme du réseau : la page de la collecte, au nom de cette ferme.
 * Qui gère la ferme y répond, membre du réseau ou non ; personne d'autre n'y apprend l'adresse publique de la collecte.
 *
 * Le décor est celui de `ResponseRouteTest` : le réseau G3, que F1 et F2 alimentent. Les adhésions que le décor n'a pas se
 * posent dans la transaction.
 *
 * Lancement : dev/test package=quotation file=CollectLink
 */
class CollectLinkTest extends ResponseRouteTest {

	/** Administrateur de F1, membre de G3. */
	const MEMBER = 'decor.f1.admin@example.org';

	/** Membre de F1 sans l'administrer, et hors du réseau. */
	const PLANNER = 'decor.f1.planning@example.org';

	/** Administrateur de F5, que rien ne rattache à G3. */
	const OUTSIDER = 'decor.f5.admin@example.org';

	const WITHOUT_FARM = 'decor.sans.structure@example.org';

	/** Équipe de G3. */
	const ADVISOR = 'decor.g3.conseiller@example.org';

	const MANAGE = [\ViewAction::class, TRUE];

	public function setUp(): void {

		parent::setUp();

		$this->seedGrid();
		$this->addProduction();

	}

	/** Ce que ce compte obtient à l'adresse de la collecte : la vue et si elle est celle de la gestion, ou l'adresse où il est conduit. */
	private function open(string $email, ?int $structure): array {

		$get = ($structure === NULL) ? [] : ['structure' => (string)$structure];

		[$action, $data] = $this->callRoute('GET', $this->getMemberPath('/collecte/'.$this->eCollect['id']), $this->getUser($email), $get);

		return ($action === \ViewAction::class) ? [$action, $data->manage] : [$action, $data];

	}

	private function getPublic(): array {
		return [\RedirectAction::class, ResponseUi::urlCollect(\structure\CommunityLib::getByStructure($this->getNetwork()), $this->eCollect).'?step=prices&structure='.\structure\FixtureLib::F1];
	}

	/** La collecte demandée aux fermes puis terminée, que les membres du réseau lisent encore. */
	private function closeRequested(): void {

		$eCollect = $this->eCollect;
		$eCollect['requestedAt'] = \Clock::datetime();

		// La demande sans son envoi, qui écrirait aux fermes du décor
		CollectLib::update($eCollect, ['requestedAt']);
		CollectLib::close($eCollect);
		$this->forgetMemoization();

	}

	/** Les messages d'une demande et d'une relance, par adresse e-mail, que `CommunityMailLib::send()` envoie tels quels. */
	private function getUrls(): array {

		$eCollect = CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id']);
		$populations = CollectLib::applyScope($eCollect, ...CollectLib::getPopulations($this->getNetwork()));

		CollectLib::addAnswers($eCollect, $populations[0], $populations[1]);

		return [
			'la demande' => array_column(CommunityLib::getRequests($this->getNetwork(), $eCollect, ...$populations), 'url', 'email'),
			'la relance' => array_column(CommunityLib::getReminders($this->getNetwork(), $eCollect, ...[...$populations, []]), 'url', 'email'),
		];

	}

	public function testTheMailLeadsToTheCollect(): void {

		foreach($this->getUrls() as $mail => $urls) {

			$url = $urls[$this->getFarm()['legalEmail']] ?? '';

			$this->assertEquals(\Lime::getUrl().'/groupe/'.\structure\FixtureLib::G3.'/releves-de-prix/collecte/'.$this->eCollect['id'].'?structure='.\structure\FixtureLib::F1, $url, $mail.' nomme la collecte et F1');

			parse_str((string)parse_url($url, PHP_URL_QUERY), $get);

			[$action, $data] = $this->callRoute('GET', ltrim((string)parse_url($url, PHP_URL_PATH), '/'), $this->getUser(self::MEMBER), $get);

			if($this->assertEquals(\ViewAction::class, $action, 'son lien s\'ouvre') === FALSE) {
				continue;
			}

			$this->assertEquals([FALSE, \structure\FixtureLib::F1], [$data->manage, $data->eStructureProducer['id'] ?? NULL], 'sur la réponse de F1');
			$this->assertTrue($data->cQuotation->notEmpty(), 'et sa grille');

		}

	}

	public function testAnAssociateOutsideTheNetworkAnswers(): void {

		$this->addMembership(self::OUTSIDER, \structure\FixtureLib::F1, 'admin');

		$this->assertEquals($this->getPublic(), $this->open(self::OUTSIDER, \structure\FixtureLib::F1), 'il est conduit à la page publique de la collecte');

		[, $data] = $this->callRoute('GET', $this->getPath(), $this->getUser(self::OUTSIDER), ['step' => 'prices', 'structure' => (string)\structure\FixtureLib::F1]);

		$this->assertEquals([\structure\FixtureLib::F1, $this->getGrid()->getIds()], [$data->eStructureProducer['id'] ?? NULL, $data->cQuotation->getIds()], 'qui lui rend la grille de F1');

		$this->closeRequested();

		$this->assertEquals($this->getPublic(), $this->open(self::OUTSIDER, \structure\FixtureLib::F1), 'terminée, la page publique le lui dit');

	}

	public function testTheNetworkAdministratorAnswersForTheirFarm(): void {

		$this->addMembership(self::WITHOUT_FARM, \structure\FixtureLib::G3, 'admin');
		$this->addMembership(self::WITHOUT_FARM, \structure\FixtureLib::F1, 'admin');

		$this->assertEquals(self::MANAGE, $this->open(self::WITHOUT_FARM, NULL), 'sans ferme nommée, la page de la collecte est celle de la gestion');
		$this->assertEquals(self::MANAGE, $this->open(self::WITHOUT_FARM, \structure\FixtureLib::F2), 'comme avec une ferme du réseau qui n\'est pas la leur');
		$this->assertEquals($this->getPublic(), $this->open(self::WITHOUT_FARM, \structure\FixtureLib::F1), 'le lien qui nomme leur ferme conduit à sa réponse');

		$this->closeRequested();

		$this->assertEquals(self::MANAGE, $this->open(self::WITHOUT_FARM, \structure\FixtureLib::F1), 'terminée, la gestion en montre les résultats');

	}

	public function testNobodyElseLearnsTheAddress(): void {

		$this->assertEquals([\ViewAction::class, FALSE], $this->open(self::MEMBER, \structure\FixtureLib::F1), 'le témoin : un membre du réseau répond sur place');
		$this->assertEquals([\ViewAction::class, FALSE], $this->open(self::ADVISOR, \structure\FixtureLib::F1), 'et l\'équipe du réseau lit la page');

		// Écrit sans `AffiliationLib` : le rattachement d'une ferme par un associé qui a cessé de l'administrer
		\structure\Affiliation::model()
			->whereStructureProducer(\structure\FixtureLib::F1)
			->whereStructureCommunity(\structure\FixtureLib::G3)
			->update(['user' => $this->getUser(self::PLANNER)]);

		$this->forgetMemoization();

		$readers = [
			'un compte sans ferme' => [self::WITHOUT_FARM, \structure\FixtureLib::F1],
			'qui a rattaché F1 sans plus l\'administrer' => [self::PLANNER, \structure\FixtureLib::F1],
			'l\'administrateur de F5, au nom de F1' => [self::OUTSIDER, \structure\FixtureLib::F1],
			'l\'administrateur de F5, au nom de F5' => [self::OUTSIDER, \structure\FixtureLib::F5],
			'une ferme qui n\'existe pas' => [self::OUTSIDER, 0],
		];

		foreach($readers as $reader => [$email, $structure]) {

			$refused = $this->open($email, NULL);

			$this->assertTrue(in_array($refused[0], [\ViewAction::class, \RedirectAction::class, \PermanentRedirectAction::class], TRUE) === FALSE, $reader.' : la page du réseau est refusée');
			$this->assertEquals($refused, $this->open($email, $structure), $reader.' : nommer la ferme ne change rien');

		}

	}

	public function testAClosedDoorStaysClosed(): void {

		$this->addMembership(self::OUTSIDER, \structure\FixtureLib::F1, 'admin');

		$refused = $this->open(self::OUTSIDER, NULL);

		CollectLib::close($this->eCollect);
		$this->forgetMemoization();

		$this->assertEquals($refused, $this->open(self::OUTSIDER, \structure\FixtureLib::F1), 'terminée sans avoir été demandée ni répondue, la collecte ne se montre pas');

		CollectLib::delete($this->eCollect);

		$this->eCollect = CollectLib::open($this->getNetwork(), ['name' => 'zzTest autre collecte', 'endsAt' => date('Y-m-d', \Clock::shift('+10 days')), 'organic' => Collect::ALL, 'sectors' => [$this->getSectorBase(Sector::VEGETABLE)['id']]]);
		$this->forgetMemoization();

		$this->assertEquals($this->getPublic(), $this->open(self::OUTSIDER, \structure\FixtureLib::F1), 'le témoin : une collecte ouverte se montre');

		$eFeature = \structure\FeatureLib::readByStructure($this->getNetwork());
		$eFeature['hasQuotation'] = FALSE;

		\structure\FeatureLib::update($eFeature, ['hasQuotation']);
		$this->forgetMemoization();

		$this->assertEquals($refused, $this->open(self::OUTSIDER, \structure\FixtureLib::F1), 'plus quand le réseau a désactivé ses relevés');

	}

}
?>
