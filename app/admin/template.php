<?php
require_once(dirname(__FILE__).'/session_csrf.php');
ob_start();
function tpl_header($title='Full-Text RSS Admin Area') {
global $admin_page;
if (!headers_sent()) {
	header("X-Robots-Tag: noindex, nofollow", true);
	header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'", true);
}
$safe_title = htmlspecialchars((string)$title, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html>
  <head>
    <title><?php echo $safe_title; ?></title>
	<meta http-equiv="Content-Type" content="text/html; charset=utf-8" />	
	<meta name="robots" content="noindex, nofollow" />
	<link rel="stylesheet" href="../css/bootstrap.min.css" type="text/css" media="screen" />
	<script type="text/javascript" src="../js/jquery.min.js"></script>
	<script type="text/javascript" src="../js/bootstrap-tooltip.js"></script>
	<script type="text/javascript" src="../js/bootstrap-popover.js"></script>
	<script type="text/javascript" src="../js/bootstrap-tab.js"></script>
	<script type="text/javascript" src="codemirror/codemirror.js"></script>
	<script type="text/javascript" src="codemirror/properties.js"></script>
	<script type="text/javascript" src="../js/admin-edit-pattern.js"></script>
	<link rel="stylesheet" href="codemirror/codemirror.css" />
  <style>
	html, body { background-color: #eee; }
	body { margin: 0; line-height: 1.4em; font-family: Arial, 'Helvetica Neue', Helvetica, sans-serif; }
	label, input, select, textarea { font-family: Arial, 'Helvetica Neue', Helvetica, sans-serif; }
	.actions { padding-left: 220px; }
	.popover .inner { width: 200px; }
	#main-container { width: 800px; padding-bottom: 60px; }
	.page-header { padding-bottom: 0; }
    .CodeMirror {border: 1px solid black; font-size:13px}
	.cm-def {color: green !important;}
	.cm-quote {color: #000 !important;}
	.CodeMirror-scroll { height: auto; overflow: visible; }
  </style>
  </head>
  <body> 
  <div class="container" id="main-container">
  <div class="navbar">
    <div class="navbar-inner">
      <div class="container">
	  <a class="brand" href="../">Full-Text RSS</a>
		<ul class="nav">
		  <li <?php if (@$admin_page == 'edit-pattern') echo 'class="active"'; ?>><a href="edit-pattern.php">Edit patterns</a></li>
		  <li>
			<form method="post" action="index.php" style="margin: 0; display: inline;">
			  <?php if (session_status() === PHP_SESSION_ACTIVE) echo ftr_csrf_field(); ?>
			  <input type="hidden" name="logout" value="1" />
			  <button type="submit" class="btn btn-link" style="padding: 10px 15px; border: 0; background: transparent; color: #999; text-shadow: 0 -1px 0 rgba(0,0,0,0.25); cursor: pointer;">Logout</button>
			</form>
		  </li>
		</ul>
      </div>
    </div>
   </div>  
  <div class="page-header"><h1><?php echo $safe_title; ?></h1></div>
<?php
}

function tpl_footer() {
?>

  </div> <!-- close container -->
  </body>
</html>
<?php
}

register_shutdown_function('tpl_footer');