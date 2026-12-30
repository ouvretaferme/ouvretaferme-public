<?php
namespace structure;

require_once __DIR__.'/StructureConnectionFixture.php';

/**
 * Un e-mail qu'un compte connecté fait repartir à la demande se plafonne comme le mot de passe oublié
 * (`ThrottleLib::acceptMailResend()`) : le renvoi d'une invitation (`structure/invite:doResend`), compté par invitation,
 * et la confirmation de son adresse (`user/verify:doSend`), comptée par compte. Sans plafond, chaque clic envoyait un
 * e-mail de plus, à une adresse que celui qui clique peut avoir saisie lui-même. La liste des invitations propose ce
 * renvoi à celles qui le permettent.
 *
 * Les pages se jouent comme `HttpRoute` les résout, sous l'administrateur de F1, en transaction annulée par
 * tearDown(). Aucun e-mail ne part : les adresses du décor sont hors de la liste d'envoi de la dev. Les compteurs
 * vivent dans Redis, hors transaction, et s'effacent en entrant et en sortant.
 *
 * Lancement : dev/test package=structure file=MailResendThrottle
 */
class MailResendThrottleTest extends \dev\TransactionTest {

	use StructureConnectionFixture;

	private Structure $eStructure;
	private \user\User $eUserAdmin;
	private \user\User $eUserInitial;
	private Invite $eInvite;

	public function init(): void {

		if(\Cache::isDisabled()) {
			throw new \Exception('Le cache est désactivé, la limitation ne peut pas se mesurer');
		}

		$this->eStructure = StructureLib::getById(FixtureLib::F1);

		if($this->eStructure->empty()) {
			throw new \Exception('Structure du décor #'.FixtureLib::F1.' introuvable : jouer structure/fixture');
		}

	}

	public function setUp(): void {

		parent::setUp();

		$this->openStructure($this->eStructure);

		$this->eUserAdmin = \user\UserLib::getByEmail('decor.f1.admin@example.org');
		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->eUserAdmin);

		$this->eInvite = new Invite([
			'structure' => $this->eStructure,
			'type' => Invite::MEMBER,
			'email' => 'renvoi.'.uniqid().'@example.org',
			'memberRole' => RoleLib::getOne($this->eStructure, 'admin'),
			'memberSection' => new Section(),
			'member' => new Member(),
			'limit' => 1,
			'expiresAt' => NULL,
			'sendMail' => FALSE,
		]);

		// Sans build() : il jugerait l'adresse et le rôle saisis, que le test fixe à des valeurs valides
		InviteLib::create($this->eInvite);

		$this->clearCounters();

	}

	public function tearDown(): void {

		$this->clearCounters();

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	protected function getTransactionModel(): \ModuleModel {
		return Invite::model();
	}

	private function clearCounters(): void {

		\user\ThrottleLib::clear('mail-resend', 'invite-'.$this->eInvite['id']);
		\user\ThrottleLib::clear('mail-resend', 'verify-'.$this->eUserAdmin['id']);

	}

	public function testAnInviteIsResentThreeTimesAnHour(): void {

		for($i = 1; $i <= \user\ThrottleLib::LIMIT_FORGOTTEN; $i++) {
			$this->assertEquals(\ReloadAction::class, $this->callPage('structure/invite:doResend', ['id' => $this->eInvite['id']]), 'renvoi '.$i.' parti');
		}

		$this->assertEquals(\FailAction::class, $this->callPage('structure/invite:doResend', ['id' => $this->eInvite['id']]), 'le renvoi de trop est refusé');

	}

	/** La liste des invitations propose le renvoi là où la route l'accepte : une adresse, une invitation qui court encore. */
	public function testTheListOffersToResend(): void {

		$invites = ['adresse' => $this->eInvite];

		foreach([
			'lien' => ['email' => NULL, 'expiresAt' => NULL],
			'expirée' => ['email' => 'expiree.'.uniqid().'@example.org', 'expiresAt' => date('Y-m-d', \Clock::shift('-1 day'))],
		] as $case => $values) {

			// Sans build(), comme celle de `setUp()` : il refuserait une date déjà passée.
			$invites[$case] = new Invite($values + $this->eInvite->extracts(['structure', 'type', 'memberRole', 'memberSection', 'member', 'limit', 'sendMail']));
			InviteLib::create($invites[$case]);

		}

		// Lues comme la liste les lit.
		$cInvite = InviteLib::getMembersByStructure($this->eStructure);

		$offered = [];

		foreach($invites as $case => $eInvite) {

			$html = new InviteUi()->getActions($cInvite->find(fn(Invite $e) => $e->is($eInvite), limit: 1));

			$this->assertTrue(str_contains($html, 'data-ajax="/structure/invite:doDelete" post-id="'.$eInvite['id'].'"'), 'le témoin, '.$case.' : la roue est là');

			$offered[$case] = str_contains($html, 'data-ajax="/structure/invite:doResend" post-id="'.$eInvite['id'].'"');

		}

		$this->assertEquals(['adresse' => TRUE, 'lien' => FALSE, 'expirée' => FALSE], $offered, 'le renvoi se propose à la seule invitation envoyée à une adresse et encore ouverte');

	}

	public function testTheVerifyEmailIsSentThreeTimesAnHour(): void {

		for($i = 1; $i <= \user\ThrottleLib::LIMIT_FORGOTTEN; $i++) {
			$this->assertEquals(\ReloadAction::class, $this->callPage('user/verify:doSend', []), 'envoi '.$i.' parti');
		}

		$this->assertEquals(\FailAction::class, $this->callPage('user/verify:doSend', []), 'l\'envoi de trop est refusé');

	}

	/**
	 * Une page jouée comme `HttpRoute` la résout, en POST. Rend la classe de l'action levée.
	 */
	private function callPage(string $page, array $post): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $post, $post];

		try {
			// Le compte connecté, que `PageLib::common()` pose pour toute page
			$data = new \stdClass();
			$data->eUserOnline = \user\ConnectionLib::getOnline();

			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $page), $data);
			return 'aucune action';
		} catch(\Action $action) {
			return get_class($action);
		} finally {
			$requestMethod->setValue(NULL, $requestMethodInitial);
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
		}

	}

}
?>
