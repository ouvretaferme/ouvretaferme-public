<?php
namespace structure;

/**
 * Les mots d'une structure comptable : une antenne, des membres.
 *
 * Elle n'existe que pour les mots : tout le reste (l'accueil, le sélecteur, les onglets, les
 * cartes) vit dans `StructureCommunityUi`, qui les rend à l'identique pour chaque type.
 * Une sous-classe qui n'a rien à dire de plus n'a rien à écrire.
 */
class StructureAccountingUi extends StructureCommunityUi {

	public static function getText(Structure $eStructure, string $text, mixed $value = 1): string {

		return match($text) {
			'of' => s("de la structure comptable"),
			'one' => s("une structure comptable"),
			'the' => s("la structure comptable"),
			'this' => s("cette structure comptable"),
			'your' => s("votre structure comptable"),
			'my' => p("Ma structure comptable", "Mes structures comptables", $value),
			'kind' => p("Structure comptable", "Structures comptables", $value),
			'propertyLogo' => s("Image de la structure comptable"),
			'propertyBanner' => s("Bandeau de la structure comptable"),
			'propertyName' => s("Nom de la structure comptable"),
			'propertyIsLegal' => throw new \UnsupportedException(),
			'propertyLegalEmail' => s("Adresse e-mail de la structure comptable"),
			'propertyPresentation' => s("Présentation de la structure comptable"),
			'farms' => s("Fermes des membres"),
			'farmsTitle' => s("Les fermes de la structure comptable"),
			'section' => p("Antenne", "Antennes", $value),
			'sectionsTitle' => s("Les antennes"),
			'sectionsFeature' => s("Répartir les membres de votre structure comptable en antennes."),
			'sectionClosed' => p("{value} antenne close", "{value} antennes closes", $value),
			'staffTitle' => p("Administrateur", "Administrateurs", $value),
			// Une structure comptable ne porte aucun droit de partage : les deux clés existent pour
			// que le `match` reste exhaustif, elles ne se rendent nulle part.
			'audienceStaff' => s("l'équipe"),
			'audienceMember' => s("les autres producteurs"),
			'audienceStaffAllow' => s("Permettre l'accès à l'équipe"),
			'audienceMemberAllow' => s("Permettre l'accès aux producteurs"),
			'audienceStaffGrant' => s("J'autorise l'accès à l'équipe"),
			'audienceMemberGrant' => s("J'autorise l'accès aux producteurs"),
			'sectionAll' => s("Toute la structure comptable"),
			'sectionManage' => s("Gérer les antennes"),
			'sectionNew' => s("Nom de l'antenne"),
			'sectionCreate' => s("Nouvelle antenne"),
			'sectionThe' => s("l'antenne"),
			'sectionThis' => s("cette antenne"),
			'sectionOf' => s("de l'antenne"),
			'sectionInvite' => s("Antenne de la personne invitée"),
			'sectionStaff' => s("Les personnes de ce rôle encadrent toute la structure comptable. Ne choisissez pas d'antenne."),
			'inviteAdminEmail' => s("Pour inviter un administrateur, indiquez son adresse e-mail, le lien ne vaudra que pour elle."),
			'inviteAdminEmailRequired' => s("Indiquez l'adresse e-mail du nouvel administrateur."),
			'inviteAdmin' => '<p>'.s("Un administrateur a les mêmes droits que vous sur la structure comptable, y compris celui de vous retirer l'administration ou de vous retirer de la structure comptable.").'</p>'.'<p>'.s("Il n'a en revanche aucun droit sur les fermes. Il voit ce que chaque ferme partage, et seuls les administrateurs d'une ferme décident de ce qu'elle partage.").'</p>'.'<p><b>'.s("N'invitez comme administrateurs que les personnes qui animent réellement la structure comptable.").'</b></p>',
			'sectionStartTitle' => s("Créez votre première antenne"),
			'sectionEmpty' => s("Vous n'avez pas encore créé d'antenne."),
			'sectionStartText' => s("Une antenne regroupe des membres de la structure comptable. Un membre dont le rôle est limité à son antenne ne voit que son antenne."),
			'sectionStartButton' => s("Créer une antenne"),
			'sectionCreated' => s("{value} créée", $value),
			'sectionOther' => s("Créer une autre antenne"),
			'membersInvite' => s("Inviter des membres"),
			'membersInviteAll' => s("Inviter des membres"),
			'membersInviteText' => s("Invitez les membres à rejoindre l'antenne, ils y seront rangés en acceptant l'invitation."),
			'sectionDeleteWarning' => p("{value} personne ne sera plus rangée dans aucune antenne.", "{value} personnes ne seront plus rangées dans aucune antenne.", $value),
			// Une structure comptable n'a ni panneau de création ni mise en route (`acceptCreateType()`,
			// `acceptCommunityStart()`) : ces quatre clés gardent le `match` exhaustif, elles ne se
			// rendent nulle part.
			'create' => s("Créer une structure comptable"),
			'createButton' => s("Créer la structure comptable"),
			'created' => s("Votre structure comptable est créée"),
			'ready' => s("Votre structure comptable est prête"),
			'delete' => s("Supprimer la structure comptable"),
			'leave' => s("Quitter la structure comptable"),
			'leaveLastAdmin' => s("Vous êtes le dernier administrateur de cette structure comptable. Nommez-en un autre avant de partir, sans quoi personne ne pourrait plus l'administrer."),
			'leaveFarms' => p("Vous ne verrez plus <b>la ferme</b> partagée avec la structure comptable.", "Vous ne verrez plus <b>les {value} fermes</b> partagées avec la structure comptable.", $value),
			'leaveMine' => p("<b>{value} de vos fermes</b> quittera aussi la structure comptable.", "<b>{value} de vos fermes</b> quitteront aussi la structure comptable.", $value),
			'leaveAccess' => s("Vous perdrez l'accès à la structure comptable."),
			'profile' => s("Profil de la structure comptable"),
			'rules' => s("Règles de la structure comptable")
		};

	}

}
?>
