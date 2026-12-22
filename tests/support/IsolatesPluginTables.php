<?php
declare(strict_types=1);

/**
 * WP_UnitTestCase wraps each test in a transaction and rolls it back. CountsWriter issues
 * START TRANSACTION, and MySQL commits an open transaction first, so the write (and whatever the
 * test did before it) survives the rollback. Rows in the three plugin tables would leak into later
 * tests and later runs, because the MySQL container persists. (Posts committed this way are
 * removed by WP_UnitTestCase at the end of each test class, so they cannot cross classes.)
 */
trait IsolatesPluginTables {

	private function empty_plugin_tables(): void {
		global $wpdb;
		$schema = LVC\schema();
		foreach ( array( $schema->table(), $schema->days_table(), $schema->months_table(), $schema->targets_table(), $schema->click_days_table(), $schema->click_months_table() ) as $table ) {
			$wpdb->query( "DELETE FROM `{$table}`" );
		}
		// The session runs with autocommit off (WP_UnitTestCase); without this the deletes would be rolled back.
		$wpdb->query( 'COMMIT' );
	}

	private function assert_history_sums_hold( LVC\Schema $schema ): void {
		global $wpdb;
		$counts = $schema->table();
		$days   = $schema->days_table();
		$months = $schema->months_table();

		$this->assertSame(
			'0',
			$wpdb->get_var( "SELECT COUNT(*) FROM `{$counts}` c LEFT JOIN (SELECT post_id, SUM(views) v FROM `{$days}` GROUP BY post_id) d ON d.post_id = c.post_id WHERE COALESCE(d.v, 0) > c.views" ),
			'SUM(days) <= counts.views'
		);
		$this->assertSame(
			'0',
			$wpdb->get_var( "SELECT COUNT(*) FROM `{$months}` m LEFT JOIN (SELECT post_id, DATE_FORMAT(`day`, '%Y-%m-01') mo, SUM(views) v FROM `{$days}` GROUP BY post_id, mo) d ON d.post_id = m.post_id AND d.mo = m.`month` WHERE COALESCE(d.v, -1) <> m.views" ),
			'each month = SUM of its days'
		);
		$this->assertSame(
			'0',
			$wpdb->get_var( "SELECT COUNT(*) FROM (SELECT DISTINCT post_id, DATE_FORMAT(`day`, '%Y-%m-01') mo FROM `{$days}`) d LEFT JOIN `{$months}` m ON m.post_id = d.post_id AND m.`month` = d.mo WHERE m.post_id IS NULL" ),
			'every day has its month row'
		);
		$this->assertSame(
			$wpdb->get_var( "SELECT COALESCE(SUM(views), 0) FROM `{$days}`" ),
			$wpdb->get_var( "SELECT COALESCE(SUM(views), 0) FROM `{$months}`" )
		);
	}

	/** V36: per target, clicks = SUM(days) = SUM(months); per (target, post, month), the month row = SUM of its days. */
	private function assert_click_sums_hold( LVC\Schema $schema ): void {
		global $wpdb;
		$targets = $schema->targets_table();
		$days    = $schema->click_days_table();
		$months  = $schema->click_months_table();

		$this->assertSame(
			'0',
			$wpdb->get_var( "SELECT COUNT(*) FROM `{$targets}` t LEFT JOIN (SELECT target, SUM(clicks) c FROM `{$days}` GROUP BY target) d ON d.target = t.target LEFT JOIN (SELECT target, SUM(clicks) c FROM `{$months}` GROUP BY target) m ON m.target = t.target WHERE COALESCE(d.c, -1) <> t.clicks OR COALESCE(m.c, -1) <> t.clicks" ),
			'target clicks = SUM(days) = SUM(months)'
		);
		$this->assertSame(
			'0',
			$wpdb->get_var( "SELECT COUNT(*) FROM `{$months}` m LEFT JOIN (SELECT target, post_id, DATE_FORMAT(`day`, '%Y-%m-01') mo, SUM(clicks) c FROM `{$days}` GROUP BY target, post_id, mo) d ON d.target = m.target AND d.post_id = m.post_id AND d.mo = m.`month` WHERE COALESCE(d.c, -1) <> m.clicks" ),
			'each click month = SUM of its days'
		);
		$this->assertSame(
			'0',
			$wpdb->get_var( "SELECT COUNT(*) FROM (SELECT DISTINCT target, post_id, DATE_FORMAT(`day`, '%Y-%m-01') mo FROM `{$days}`) d LEFT JOIN `{$months}` m ON m.target = d.target AND m.post_id = d.post_id AND m.`month` = d.mo WHERE m.target IS NULL" ),
			'every click day has its month row'
		);
		$this->assertSame(
			'0',
			$wpdb->get_var( "SELECT COUNT(*) FROM `{$days}` d LEFT JOIN `{$targets}` t ON t.target = d.target WHERE t.target IS NULL" ),
			'every click day has its target'
		);
	}
}
