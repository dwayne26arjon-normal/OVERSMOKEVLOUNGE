SET @add_refund_method = IF(
    EXISTS(
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
            AND table_name = 'refund_requests'
            AND column_name = 'refund_method'
    ),
    'SELECT 1',
    'ALTER TABLE refund_requests ADD COLUMN refund_method VARCHAR(500) NULL AFTER approved_amount'
);
PREPARE add_refund_method_stmt FROM @add_refund_method;
EXECUTE add_refund_method_stmt;
DEALLOCATE PREPARE add_refund_method_stmt;
