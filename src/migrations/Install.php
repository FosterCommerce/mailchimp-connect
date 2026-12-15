<?php

namespace fostercommerce\mailchimpconnect\migrations;

use craft\db\Migration;
use craft\db\Table;
use fostercommerce\mailchimpconnect\records\OrderCampaign;

/**
 * Install migration.
 */
class Install extends Migration
{
	#[\Override]
	public function safeUp(): bool
	{
		$this->createTable(OrderCampaign::TABLE, [
			'orderId' => $this->integer()->notNull(),
			'campaignId' => $this->string(50)->notNull(),
			'landingSite' => $this->string(255),
			'dateCreated' => $this->dateTime()->notNull(),
			'dateUpdated' => $this->dateTime()->notNull(),
			'uid' => $this->uid(),
			'PRIMARY KEY([[orderId]])',
		]);

		// Key orders by their element row, since Commerce may not be installed yet
		$this->addForeignKey(null, OrderCampaign::TABLE, ['orderId'], Table::ELEMENTS, ['id'], 'CASCADE');

		return true;
	}

	#[\Override]
	public function safeDown(): bool
	{
		$this->dropTableIfExists(OrderCampaign::TABLE);

		return true;
	}
}
