<?php
namespace structure;

/**
 * Les mots d'un réseau d'accompagnement : des sous-groupes, des membres, des fermes projet, et le partage d'une ferme, qui
 * tient en une étape.
 *
 * Le reste (l'accueil, le sélecteur, les onglets, les cartes) vit dans `StructureCommunityUi`, qui le rend à l'identique
 * pour chaque type. Une sous-classe qui n'a rien à dire de plus n'a rien à écrire.
 */
class StructureNetworkUi extends StructureCommunityUi {

	public static function getText(Structure $eStructure, string $text, mixed $value = 1): string {

		return match($text) {
			'of' => s("du réseau"),
			'one' => s("un réseau d'accompagnement"),
			'the' => s("le réseau"),
			'this' => s("ce réseau"),
			'your' => s("votre réseau"),
			'my' => p("Mon réseau", "Mes réseaux", $value),
			'kind' => p("Réseau", "Réseaux", $value),
			'propertyLogo' => s("Image du réseau"),
			'propertyBanner' => s("Bandeau du réseau"),
			'propertyName' => s("Nom du réseau"),
			'propertyIsLegal' => throw new \UnsupportedException(),
			'propertyLegalEmail' => s("Adresse e-mail du réseau"),
			'propertyLegalName' => s("Raison sociale de l'organisme"),
			'propertyLegalNameEmpty' => s("Si vide, c'est le nom du réseau qui sera utilisé sur les inscriptions et les attestations"),
			'propertyPresentation' => s("Présentation du réseau"),
			'farms' => s("Fermes des membres"),
			'farmsTitle' => s("Les fermes du réseau"),
			'section' => p("Sous-groupe", "Sous-groupes", $value),
			'sectionsTitle' => s("Les sous-groupes"),
			'sectionsFeature' => s("Faire des sous-groupes de fermes dans votre réseau."),
			'sectionClosed' => p("{value} sous-groupe clos", "{value} sous-groupes clos", $value),
			// Les conseillers rejoignent les administrateurs : ils accompagnent le réseau, ils
			// n'y adhèrent pas comme une ferme membre.
			'staffTitle' => s("Équipe du réseau"),
			'audienceStaff' => s("l'équipe du réseau"),
			'audienceMember' => s("les autres producteurs"),
			'audienceStaffAllow' => s("Demander l'accès pour l'équipe du réseau"),
			'audienceMemberAllow' => s("Demander l'accès pour les producteurs du réseau"),
			'audienceStaffGrant' => s("J'autorise l'accès à l'équipe du réseau"),
			'audienceMemberGrant' => s("J'autorise l'accès aux producteurs du réseau"),
			'dashboardStaff' => s("Tableau de bord de l'équipe du réseau"),
			'dashboardMember' => s("Tableau de bord des producteurs"),
			// « Réseau » pour l'ensemble, « sous-groupe » pour la partie (décidé le 2026-12-23) : « groupe » seul
			// désignerait l'un ou l'autre selon l'écran.
			'sectionAll' => s("Tout le réseau"),
			'sectionManage' => s("Gérer les sous-groupes"),
			'sectionNew' => s("Nom du sous-groupe"),
			'sectionCreate' => s("Nouveau sous-groupe"),
			'sectionThe' => s("le sous-groupe"),
			'sectionThis' => s("ce sous-groupe"),
			'sectionOf' => s("du sous-groupe"),
			'sectionInvite' => s("Sous-groupe"),
			'sectionStaff' => s("Les personnes de ce rôle encadrent tout le réseau. Ne choisissez pas de sous-groupe."),
			'inviteAdminEmailRequired' => s("Invitez un administrateur ou un conseiller à son adresse e-mail."),
			'inviteAdmin' => s("Un administrateur a les mêmes droits que vous sur le réseau, y compris celui de vous retirer l'administration.").' '.s("N'invitez comme administrateurs que les personnes qui animent réellement le réseau."),
			'sectionStartTitle' => s("Créez votre premier sous-groupe"),
			'sectionEmpty' => s("Vous n'avez pas encore créé de sous-groupe."),
			'sectionStartText' => s("Un sous-groupe rassemble des membres du réseau. Un membre dont le rôle est limité à son sous-groupe ne voit que celui-ci."),
			'sectionStartButton' => s("Créer un sous-groupe"),
			'sectionCreated' => s("{value} créé", $value),
			'sectionOther' => s("Créer un autre sous-groupe"),
			'membersInvite' => s("Inviter des membres"),
			'membersInviteAll' => s("Inviter des membres"),
			'membersInviteText' => s("Invitez vos producteurs et vos collègues à rejoindre votre réseau."),
			'sectionDeleteWarning' => p("{value} personne ne sera plus rangée dans aucun sous-groupe.", "{value} personnes ne seront plus rangées dans aucun sous-groupe.", $value),
			'create' => s("Créer un réseau"),
			'createButton' => s("Créer le réseau"),
			'created' => s("Votre réseau est créé"),
			'ready' => s("Votre réseau est prêt"),
			'delete' => s("Supprimer le réseau"),
			'leave' => s("Quitter le réseau"),
			'leaveLastAdmin' => s("Vous êtes le dernier administrateur de ce réseau. Nommez-en un autre avant de partir, sans quoi personne ne pourrait plus l'administrer."),
			'leaveFarms' => p("Vous ne verrez plus <b>la ferme</b> partagée avec le réseau.", "Vous ne verrez plus <b>les {value} fermes</b> partagées avec le réseau.", $value),
			'leaveMine' => p("<b>{value} de vos fermes</b> quittera aussi le réseau.", "<b>{value} de vos fermes</b> quitteront aussi le réseau.", $value),
			'leaveAccess' => s("Vous perdrez l'accès au réseau."),
			'profile' => s("Profil du réseau"),
			'rules' => s("Règles du réseau")
		};

	}

	/**
	 * Une phrase qui dit ce que la ferme contient, sans promettre la suite : le partage a son propre
	 * bloc, qui vient une fois la ferme créée (décidé le 2026-12-06).
	 */
	protected function getOnboardingFarmText(Structure $eStructure): string {
		return s("Vous y saisissez vos cultures, vos ventes et vos observations.");
	}

	/** La création d'une ferme depuis le réseau, qui ramène à « Mes fermes » pour l'y partager (`structure/system:doUpdateProductions`). */
	public static function urlCreateProducer(Structure $eStructure): string {
		return '/demarrer/ferme?network='.$eStructure['id'];
	}

	protected function getOnboardingFarmUrl(Structure $eStructure): string {
		return self::urlCreateProducer($eStructure);
	}

	public static function urlShareStructure(Structure $eStructure, Structure $eStructureProducer): string {
		return '/structure/community:shareStructure?id='.$eStructure['id'].'&structureProducer='.$eStructureProducer['id'];
	}

	/**
	 * Le partage d'une ferme en une étape : la phrase et la question de l'invitation (`InviteUi`). Ce que la ferme dit
	 * d'elle-même se complète ensuite, depuis sa carte (`SystemUi::updateSharePanel()`).
	 */
	public function shareStructure(Structure $eStructure, Community $eCommunity, int $members, Structure $eStructureProducer, System $eSystem): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/structure/community:doShareStructure');

			$h .= $form->hidden('id', $eStructure);
			$h .= $form->hidden('structureProducer', $eStructureProducer);

			$h .= self::getFarm($eStructureProducer);
			$h .= '<p class="mt-1">'.static::getShareText($eStructure, $eStructureProducer).'</p>';
			$h .= self::getAccessQuestion($form, $eStructure);

			$h .= '<div class="mt-2">'.$form->submit(s("Partager la ferme"), ['class' => 'btn btn-primary']).'</div>';

		$h .= $form->close();

		return new \Panel(
			id: 'panel-community-share',
			title: s("Partager une ferme avec ce réseau"),
			subTitle: encode($eStructure['name']),
			body: $h
		);

	}

	/** L'adresse du réseau (`legalEmail`), que ses pages de formation donnent déjà à tous. */
	protected static function getStaffContact(Structure $eStructure): string {
		return '<a href="mailto:'.encode($eStructure['legalEmail']).'" class="btn btn-outline-primary">'.\Asset::icon('envelope').' '.s("Écrire à l'équipe").'</a>';
	}

	/**
	 * L'équipe a la liste de ses fermes dans leur onglet (`network\ProducerUi::getList()`), et ne trouve ici que la carte et
	 * les fermes projet du réseau. Un producteur lit la carte, puis les fermes.
	 */
	public function getStructures(Structure $eStructure, Community $eCommunity, \Collection $cStructureMine, \Collection $cStructureProject, \Collection $cStructureMember, bool $canManage, bool $hasShareable, bool $hasProducer, Section $eSection = new Section(), bool $onboarding = FALSE, string $membersHead = ''): string {

		if(
			$eStructure->getMember()->isStaff() === FALSE or
			($cStructureMine->empty() and $cStructureMember->empty())
		) {
			return parent::getStructures($eStructure, $eCommunity, $cStructureMine, $cStructureProject, $cStructureMember, $canManage, $hasShareable, $hasProducer, $eSection, $onboarding, $membersHead);
		}

		$h = ($membersHead !== '') ? $membersHead : '<div class="util-empty">'.s("Aucune ferme n'a encore indiqué son lieu.").'</div>';

		if($cStructureProject->notEmpty()) {
			$h .= '<h3>'.s("Fermes projet").'</h3>';
			$h .= '<div class="member-structures util-cards util-cards-2">'.self::getProjectPanels($cStructureProject).'</div>';
		}

		return $h;

	}

	/** Le repère mène à la fiche que le réseau tient de la ferme, pour qui peut l'ouvrir (`network\Producer::canReadProfile()`). */
	protected function getMapPopup(Structure $eStructure): string {

		$h = '<div><b>'.encode($eStructure['name']).'</b></div>';
		$h .= '<div class="util-annotation">'.encode($eStructure['eSystem']['place']).'</div>';
		$h .= '<div>'.self::getStructureMembers($eStructure).'</div>';

		if($eStructure['url'] !== '') {
			$h .= '<div class="mt-1"><a href="'.encode($eStructure['url']).'" class="btn btn-sm btn-outline-primary">'.s("Voir la ferme").'</a></div>';
		}

		return $h;

	}

	protected static function getPlace(Structure $eStructure): ?string {
		return $eStructure['eSystem']['place'] ?? $eStructure['legalCity'];
	}

	/**
	 * L'équipe d'un réseau lit les ateliers de toutes ses fermes, profil fermé compris (`CommunityRightLib::readsSystem()`).
	 */
	public static function getShareText(Structure $eStructure, Structure $eStructureProducer): string {

		$h = parent::getShareText($eStructure, $eStructureProducer);

		if($eStructureProducer['profileVisibility'] === Structure::NONE) {
			$h .= ' '.s("L'équipe du réseau verra aussi ses ateliers, ses surfaces et son système de culture, qui peuvent servir à des statistiques, sans son nom.");
		}

		return $h;

	}

	/**
	 * L'accès de l'équipe aux données de production, seul public qui puisse les lire dans un réseau
	 * (`CommunityRightLib::RIGHTS`), demandé à l'entrée dans le réseau comme au partage d'une ferme. La question ne se
	 * pose que si le réseau le demande, et « non » est la réponse d'avance.
	 */
	public static function getAccessQuestion(\util\FormUi $form, Structure $eStructure): string {

		if(in_array(Community::STAFF, $eStructure->askedCommunityAudiences('shareProduction'), TRUE) === FALSE) {
			return '';
		}

		$h = '<h3 class="mt-2">'.s("Donnez-vous accès à votre production ?").'</h3>';
		$h .= '<p>'.s("L'équipe du réseau pourrait consulter ces données, sans les modifier.").'</p>';
		$h .= \main\DesignUi::getCheckList(CommunityUi::getRightLabels()['shareProduction'][2]);

		$h .= '<div class="mt-1">';
			$h .= $form->radios('shareProduction[]', [
				'' => s("Non, pas pour le moment"),
				Community::STAFF => s("Oui, je donne cet accès")
			], '', ['required' => TRUE]);
		$h .= '</div>';

		return $h;

	}

	/**
	 * Une carte par ferme partagée, avec ce que le réseau en voit et ses deux gestes, puis les fermes à partager. Les droits ne se
	 * lisent que si le réseau demande la production.
	 */
	public function getShareChoice(Structure $eStructure, \Collection $cStructure, \Collection $cStructureShared, bool $hasProducer): string {

		if($cStructure->empty() and $cStructureShared->empty()) {
			return $this->getShareEmpty($eStructure, $hasProducer);
		}

		$h = '';

		if($cStructureShared->notEmpty()) {

			$cards = '';

			foreach($cStructureShared as $eStructureShared) {

				$cards .= '<div class="util-deck">';

					$cards .= \main\DesignUi::getDeckHeadVisual(StructureUi::getLogo($eStructureShared, '2.5rem', 'util-icon-round'), encode($eStructureShared['name']), more: self::getFarmVisibility($eStructureShared).self::getFarmReading($eStructureShared));

					if(self::getAskedRights($eStructure) !== []) {
						$cards .= '<div class="util-deck-content">'.self::getRightsTable($eStructure, $eStructureShared).'</div>';
					}

					$cards .= '<div class="util-deck-band util-deck-band-doors">';
						$cards .= '<a href="'.SystemUi::urlUpdateShare($eStructureShared['eSystem']).'" class="btn btn-sm btn-outline-primary">'.s("Décrire ma ferme").'</a>';
						$cards .= static::getShareRemove($eStructure, $eStructureShared);
					$cards .= '</div>';

				$cards .= '</div>';

			}

			$h .= '<h3>'.p("Partagée avec ce réseau", "Partagées avec ce réseau", $cStructureShared->count()).'</h3>';
			$h .= '<div class="util-cards util-cards-1 mb-2">'.$cards.'</div>';

		}

		if($cStructure->notEmpty()) {

			$cards = '';

			foreach($cStructure as $eStructureShareable) {

				$cards .= '<div class="util-deck">';
					$cards .= self::getShareChoiceHead($eStructureShareable);
					$cards .= '<div class="util-deck-band util-deck-band-doors">';
						$cards .= '<a href="'.self::urlShareStructure($eStructure, $eStructureShareable).'" class="btn btn-sm btn-primary">'.s("Partager la ferme").'</a>';
					$cards .= '</div>';
				$cards .= '</div>';

			}

			$h .= '<h3>'.($cStructureShared->empty() ?
				p("Ferme à partager", "Fermes à partager", $cStructure->count()) :
				p("Autre ferme à partager", "Autres fermes à partager", $cStructure->count())).'</h3>';
			$h .= '<div class="util-cards util-cards-1">'.$cards.'</div>';

		}

		return $h;

	}

	/** Une ferme par son logo et son nom, `$more` dessous. */
	public static function getFarm(Structure $eStructureProducer, string $more = ''): string {

		return \main\DesignUi::getVignette('div', StructureUi::getLogo($eStructureProducer, '2.5rem', 'util-icon-round'), '<div><b>'.encode($eStructureProducer['name']).'</b>'.$more.'</div>');

	}

	/** Ce que les membres voient d'une ferme partagée. Sans lieu, elle n'est pas sur la carte, et sa description le lui donne. */
	public static function getFarmVisibility(Structure $eStructureProducer): string {

		return '<div class="util-annotation">'.(($eStructureProducer['eSystem']['placeLngLat'] === NULL) ?
			s("Indiquez son lieu pour la situer sur la carte") :
			s("Son nom et son lieu sont visibles sur la carte")).'</div>';

	}

	/** Ce que le réseau lit d'une ferme partagée, hors de son plan de culture : son équipe toujours, ses membres quand le profil leur est ouvert. */
	protected static function getFarmReading(Structure $eStructureProducer): string {

		return '<div class="util-annotation">'.(($eStructureProducer['profileVisibility'] === Structure::NONE) ?
			s("L'équipe du réseau voit ses ateliers, ses surfaces et son système de culture") :
			s("Les membres du réseau voient ses ateliers, ses surfaces et son système de culture")).'</div>';

	}

}
?>
