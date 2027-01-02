<?php
/**
 * 渲染一个后台页（已登录）并把 HTML 打到 stdout。
 * 由需要「页面级」断言的契约测试通过环境变量调用：
 *   OF_TEST_DATA_DIR  临时数据目录（测试自己准备内容）
 *   OF_TEST_PAGE      admin/ 下的页面名（不含 .php）
 *   OF_TEST_QUERY     查询串（可空）
 * 注意：文件名不以 _test.php 结尾，不会被契约套件当成测试收走。
 */
$tmp = (string)getenv('OF_TEST_DATA_DIR');
$page = (string)getenv('OF_TEST_PAGE');
$query = (string)getenv('OF_TEST_QUERY');

define('DATA_DIR', $tmp);
define('SITE_ROOT', dirname(__DIR__));
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/admin/' . $page . '.php';
$_SERVER['REQUEST_URI'] = '/xmp/' . $page . ($query !== '' ? '?' . $query : '');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
parse_str($query, $_GET);

$sessDir = $tmp . '/sess';
@mkdir($sessDir, 0700, true);
$sid = 'segtest';
file_put_contents($sessDir . '/sess_' . $sid, 'admin_login|b:1;admin_user|s:4:"root";admin_role|s:5:"admin";');
ini_set('session.save_path', $sessDir);
ini_set('session.use_strict_mode', '0');
$_COOKIE['PHPSESSID'] = $sid;

require_once SITE_ROOT . '/admin/config.php';
restore_exception_handler();
include SITE_ROOT . '/admin/' . $page . '.php';
