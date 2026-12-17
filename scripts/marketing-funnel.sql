-- ===== 1. پلن‌ها =====
SELECT '--- PLANS ---' AS s;
SELECT id, name, slug, is_free, price, article_limit, site_limit, is_active FROM plans;

-- ===== 2. قیف اصلی =====
SELECT '--- FUNNEL ---' AS s;
SELECT
 (SELECT COUNT(*) FROM users)                                              AS total_users,
 (SELECT COUNT(*) FROM users WHERE phone_verified_at IS NOT NULL)          AS phone_verified,
 (SELECT COUNT(DISTINCT user_id) FROM sites WHERE deleted_at IS NULL)      AS users_with_site,
 (SELECT COUNT(DISTINCT s.user_id) FROM sites s WHERE s.deleted_at IS NULL AND s.status='completed') AS users_site_analyzed,
 (SELECT COUNT(DISTINCT s.user_id) FROM sites s JOIN site_connections c ON c.site_id=s.id WHERE c.status='connected') AS users_wp_connected,
 (SELECT COUNT(DISTINCT s.user_id) FROM sites s JOIN articles a ON a.website_id=s.id) AS users_any_article,
 (SELECT COUNT(DISTINCT s.user_id) FROM sites s JOIN articles a ON a.website_id=s.id WHERE a.status='completed') AS users_completed_article,
 (SELECT COUNT(DISTINCT s.user_id) FROM sites s JOIN articles a ON a.website_id=s.id WHERE a.wp_sync_status='synced') AS users_published_to_wp,
 (SELECT COUNT(DISTINCT user_id) FROM subscriptions) AS users_any_sub,
 (SELECT COUNT(DISTINCT sub.user_id) FROM subscriptions sub JOIN plans p ON p.id=sub.plan_id WHERE p.is_free=1) AS users_free_sub,
 (SELECT COUNT(DISTINCT sub.user_id) FROM subscriptions sub JOIN plans p ON p.id=sub.plan_id WHERE p.is_free=0) AS users_paid_sub,
 (SELECT COUNT(DISTINCT user_id) FROM payments WHERE status='success') AS paying_users,
 (SELECT COUNT(*) FROM payments WHERE status='success') AS successful_payments,
 (SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='success') AS total_revenue,
 (SELECT COUNT(*) FROM payments WHERE status='pending') AS abandoned_payments,
 (SELECT COUNT(*) FROM articles) AS total_articles,
 (SELECT COUNT(*) FROM articles WHERE status='completed') AS completed_articles,
 (SELECT COUNT(*) FROM sites WHERE deleted_at IS NULL) AS total_sites;

-- ===== 3. رشد ماهانه ثبت‌نام و درآمد =====
SELECT '--- MONTHLY SIGNUPS ---' AS s;
SELECT DATE_FORMAT(created_at,'%Y-%m') m, COUNT(*) signups FROM users GROUP BY m ORDER BY m;
SELECT '--- MONTHLY REVENUE ---' AS s;
SELECT DATE_FORMAT(created_at,'%Y-%m') m, COUNT(*) cnt, SUM(amount) rev
FROM payments WHERE status='success' GROUP BY m ORDER BY m;

-- ===== 4. وضعیت اشتراک‌ها =====
SELECT '--- SUBS BY PLAN/STATUS ---' AS s;
SELECT p.name, p.is_free, sub.status, COUNT(*) cnt, COUNT(DISTINCT sub.user_id) users
FROM subscriptions sub JOIN plans p ON p.id=sub.plan_id
GROUP BY p.name, p.is_free, sub.status ORDER BY p.is_free, p.name;

-- ===== 5. سگمنت‌های کمپین (تعداد) =====
SELECT '--- SEGMENTS ---' AS s;
SELECT 'A: ثبت‌نام کرد، سایت وصل نکرد' seg, COUNT(*) n FROM users u
  WHERE NOT EXISTS (SELECT 1 FROM sites s WHERE s.user_id=u.id AND s.deleted_at IS NULL)
UNION ALL
SELECT 'B: سایت دارد، هیچ مقاله‌ای نساخت', COUNT(DISTINCT u.id) FROM users u
  JOIN sites s ON s.user_id=u.id AND s.deleted_at IS NULL
  WHERE NOT EXISTS (SELECT 1 FROM articles a WHERE a.website_id=s.id)
UNION ALL
SELECT 'C: مقاله ساخت ولی هرگز نخرید', COUNT(DISTINCT u.id) FROM users u
  JOIN sites s ON s.user_id=u.id JOIN articles a ON a.website_id=s.id
  WHERE NOT EXISTS (SELECT 1 FROM payments pm WHERE pm.user_id=u.id AND pm.status='success')
UNION ALL
SELECT 'D: خرید کرد، الان اشتراک فعال ندارد (چرن)', COUNT(DISTINCT pm.user_id) FROM payments pm
  WHERE pm.status='success'
  AND NOT EXISTS (SELECT 1 FROM subscriptions sb WHERE sb.user_id=pm.user_id AND sb.status='active' AND (sb.ends_at IS NULL OR sb.ends_at>NOW()))
UNION ALL
SELECT 'E: اشتراک فعال همین الان', COUNT(DISTINCT user_id) FROM subscriptions
  WHERE status='active' AND (ends_at IS NULL OR ends_at>NOW())
UNION ALL
SELECT 'F: پرداخت ناتمام (pending) و هرگز موفق نشد', COUNT(DISTINCT pm.user_id) FROM payments pm
  WHERE pm.status='pending'
  AND NOT EXISTS (SELECT 1 FROM payments p2 WHERE p2.user_id=pm.user_id AND p2.status='success')
UNION ALL
SELECT 'G: ۳۰ روز اخیر لاگین نکرده (کاربر خفته)', COUNT(*) FROM users u
  WHERE NOT EXISTS (SELECT 1 FROM user_login_logs l WHERE l.user_id=u.id AND l.created_at>DATE_SUB(NOW(),INTERVAL 30 DAY));

-- ===== 6. چرا نخریدند (نظرسنجی خروج) =====
SELECT '--- EXIT SURVEY ---' AS s;
SELECT reason_key, COUNT(*) n FROM subscription_exit_surveys GROUP BY reason_key ORDER BY n DESC;

-- ===== 7. کیفیت دیتای تماس =====
SELECT '--- CONTACTABLE ---' AS s;
SELECT COUNT(*) total,
 SUM(phone IS NOT NULL AND phone<>'') has_phone,
 SUM(email IS NOT NULL AND email<>'') has_email,
 SUM(email_verified_at IS NOT NULL) email_verified
FROM users;
