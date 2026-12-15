<?php

namespace fostercommerce\mailchimpconnect\records;

use craft\db\ActiveRecord;

/**
 * Order campaign record.
 *
 * @property int $orderId
 * @property string $campaignId
 * @property string|null $landingSite
 *
 * @since 1.0.0
 */
class OrderCampaign extends ActiveRecord
{
	public const string TABLE = '{{%mailchimpconnect_ordercampaigns}}';

	#[\Override]
	public static function tableName(): string
	{
		return self::TABLE;
	}
}
