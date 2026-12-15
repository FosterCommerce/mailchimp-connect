<?php

namespace fostercommerce\mailchimpconnect\enums;

/**
 * Which customers' past orders and accounts the backfills send to Mailchimp.
 *
 * @since 1.0.0
 */
enum BackfillScope: string
{
	case All = 'all';

	// Send only subscribed, pending and transactional contacts, so the backfill doesn’t add new contacts
	case AudienceContacts = 'audienceContacts';
}
