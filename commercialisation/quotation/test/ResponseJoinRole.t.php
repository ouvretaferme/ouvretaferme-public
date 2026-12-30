<?php
namespace quotation;

/**
 * Le rôle que donne « Rejoindre et répondre », la carte d'adhésion d'une collecte ouverte.
 *
 * La page est publique : quel que soit le lien d'invitation que le réseau a déjà, une ferme qui passe
 * par là entre comme membre. Le choix du lien est éprouvé par `structure\InviteLink`, ce cas tient la
 * page elle-même, du clic à l'adhésion écrite.
 *
 * Le décor et le jeu des routes sont ceux de `ResponseRouteTest` : le réseau G3, et la ferme F4 que
 * son administrateur n'a rattachée à aucun groupe.
 *
 * Lancement : dev/test package=quotation file=ResponseJoinRole
 */
class ResponseJoinRoleTest extends ResponseRouteTest {

	const ADMIN = 'decor.f4.admin@example.org';

	public function testTheTeamLinkDoesNotLetAFarmIn(): void {

		$eStructure = $this->getNetwork();

		// Un lien de conseiller sans adresse ne se crée plus (`Invite::requiresEmail()`) : écrit sans `build()`, qui le
		// refuserait, tel qu'une base en garde d'avant cette règle.
		\structure\InviteLib::create(new \structure\Invite([
			'structure' => $eStructure,
			'type' => \structure\Invite::MEMBER,
			'memberRole' => \structure\RoleLib::getOne($eStructure, 'advisor'),
			'email' => NULL
		]));

		$eUser = $this->getUser(self::ADMIN);

		[$action, $url] = $this->callRoute('POST', $this->getPath(':doJoin'), $eUser, [], $this->getCollectPost());

		if($this->assertEquals(\RedirectAction::class, $action, 'le clic mène à une invitation') === FALSE) {
			return;
		}

		parse_str(parse_url($url, PHP_URL_QUERY), $query);

		[$action] = $this->callRoute('POST', 'structure/invite:doJoin', $eUser, [], [
			'key' => $query['key'],
			'do' => 1,
			'origin' => 'quotation',
			'structureProducer' => \structure\FixtureLib::F4,
			'tos' => 1,
			'charter' => 1,
		]);

		$this->assertEquals(\RedirectAction::class, $action, 'la ferme rejoint le réseau');

		$eMember = \structure\Member::model()
			->select(['role' => ['fqn']])
			->whereStructure($eStructure)
			->whereUser($eUser)
			->get();

		$this->assertEquals('member', $eMember['role']['fqn'], 'comme membre, jamais comme conseiller');

	}

}
?>
