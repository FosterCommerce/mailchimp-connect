<?php

namespace fostercommerce\mailchimpconnect\web\assets\sync;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * Script for the Sync with Mailchimp button on edit screens.
 *
 * @since 1.0.0
 */
class SyncAsset extends AssetBundle
{
	#[\Override]
	public function init(): void
	{
		$this->sourcePath = __DIR__ . '/dist';
		$this->depends = [CpAsset::class];
		$this->js = ['sync.js'];

		parent::init();
	}
}
