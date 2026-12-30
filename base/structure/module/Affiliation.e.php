<?php
namespace structure;

class Affiliation extends AffiliationElement {

	// Un réseau invite une ferme à partager ses données de production au plus une fois sur cette durée : l'invitation
	// part chez les administrateurs de la ferme, et la répéter chaque jour se lirait comme une relance insistante.
	const PRODUCTION_INVITATION_DAYS = 7;

	public function canRead(): bool {
		return TRUE;
	}

	/**
	 * Le moment où le réseau peut de nouveau inviter la ferme, depuis sa dernière invitation.
	 */
	public static function getProductionInvitableAt(string $invitedAt): string {
		return date('Y-m-d H:i:s', strtotime($invitedAt.' + '.self::PRODUCTION_INVITATION_DAYS.' days'));
	}

	public static function acceptProductionInvitation(?string $invitedAt): bool {

		return (
			$invitedAt === NULL or
			self::getProductionInvitableAt($invitedAt) <= \Clock::datetime()
		);

	}

}
?>
