<?php
// 20261223 CL/MMR SST-945 Only a user with the case right opens the templates, and a template is deleted by a POST with the session's token, not by a link.
//                 The case id is read once, so a delete posted without one returns to the list without a warning.

/**
 * Injected by ../includes/online.php, included below:
 * @var string|null $sag_rettigheder
 */

@session_start();	# Skal angives oeverst i filen??!!
	$s_id=session_id();

	
	$bg="nix";
	$header='nix';

	$menu_sager='id="menuActive"';
	$menu_dagbog=NULL;
	$menu_kunder=NULL;
	$menu_loen=NULL;
	$menu_ansatte=NULL;

	$modulnr=0;
	include(__DIR__ . "/../includes/connect.php");
	include(__DIR__ . "/../includes/online.php");
	include(__DIR__ . "/../includes/std_func.php");
	include_once(__DIR__ . '/sagerIncludes/sagerPageAccess.php');
	# SST-945 The templates are reached from the offer, which the case right opens.
	sager_require_any_right($sag_rettigheder, [SagerPermission::MANAGE_CASES]);
	if (empty($_SESSION['csrf_token'])) {
		$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	}
	



function deleteTemplate($tempid) {
    $result = db_modify("DELETE FROM sagstekster WHERE id = " . (int)$tempid,__FILE__ . " linje " . __LINE__);
    return $result;
}

function selectTemplates() {
    $sql = db_select("SELECT * FROM sagstekster ORDER BY id DESC",__FILE__ . " linje " . __LINE__);
    while ($row = db_fetch_array($sql)) {
        $template[] = $row;
    }
    if(isset($template)){
		return $template;
	}
}

/**
 * Deletes the template a Slet button posted, once the session's token is checked, and returns to the list.
 *
 * @param int        $templateId The sagstekster id the button posted.
 * @param int        $caseId     The case the list was opened from, kept in the address the list returns to.
 * @param int|string $sprogId    The user's language id.
 * @return string The message to show under the list when the delete failed; a delete that succeeds ends the request
 *                with a redirect.
 */
function handleTemplateDelete(int $templateId, int $caseId, $sprogId): string {
	perm_require_post_csrf(false);
	$result = deleteTemplate($templateId);
	if ($result) {
		header('location:template_list.php?sag_id=' . $caseId);
		exit();
	}
	return '<p>' . findtekst('803|Skabelon', $sprogId) . ' ' . $result . '</p>';
}

$id = (int)ifset($_GET, 'sag_id', 0);
if (isset($_POST['delete'])) {
	$error = handleTemplateDelete((int)$_POST['delete'], $id, $sprog_id);
}
/*
echo '<pre>';
print_r($template);
echo '</pre>';*/
?>
<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/loose.dtd">
<html>
    <head>
        <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
        <link rel="stylesheet" type="text/css" href="../css/main.css">
        

        <title><?php echo findtekst('2783|Stillads', $sprog_id); ?></title>
    </head>
    <body>
        <div id="wrapper"> 
      <?php  include ("../includes/sagsmenu.php"); ?>
            

            <div id="breadcrumbbar">

                <ul id="breadcrumb">
                    <li><a href="sager.php" title="<?php echo findtekst('2774|Sager', $sprog_id); ?>"><img src="../img/home.png" alt="<?php echo findtekst('2774|Sager', $sprog_id); ?>" class="home" /></a></li>
                    <li><a href="sager.php" title="<?php echo findtekst('2774|Sager', $sprog_id); ?>"><?php echo findtekst('2774|Sager', $sprog_id); ?></a></li>
                    <li><a href="tilbud.php?sag_id=<?php echo $id ?>" title="<?php echo findtekst('812|Tilbud', $sprog_id); ?>"><?php echo findtekst('812|Tilbud', $sprog_id); ?></a></li>
                    <!--<li><a href="#" title="Sample page 2">Sample page 2</a></li>
                    <li><a href="#" title="Sample page 3">Sample page 3</a></li>
                    <li>Current page</li>-->
                    <li><?php echo findtekst('3241|Opret/ret skabeloner', $sprog_id); ?></li>
                </ul>

            </div><!-- end of breadcrumbbar -->

            <div id="leftmenuholder">
                <div class="leftmenu">
                    <div class="leftmenuhead"><?php echo findtekst('812|Tilbud', $sprog_id); ?>:</div>
                    <ul>
                        <li><a href="tilbud.php?sag_id=<?php echo $id ?>"><?php echo findtekst('2814|Tilbage til tilbud', $sprog_id); ?></a></li>
                        
                    </ul>
                </div><!-- end of leftmenu -->


            </div><!-- end of leftmenuholder -->

            <div class="maincontent">

                <div class="content"> 
                    
                        <p style="margin:5px 0px 10px 0px;"><a href="template_form.php?sag_id=<?php echo $id ?>" class="button blue small"><?php echo findtekst('3246|Opret skabelon', $sprog_id); ?></a></p>
                        <hr>
                        <?php
                        $data = selectTemplates();
                        echo '
                        <table width="778" class="templateListTable" border="0" cellspacing="0" cellpadding="0">
                                <tr>
                                        <th>'.findtekst('3244|Skabelonnavn', $sprog_id).'</th>			
                                        <th colspan="2">&nbsp;</th>
                                </tr>
                        ';
												if(is_array($data)){
													foreach($data as $key => $temp)
													{
														$on_click = 'onclick="document.location=\'template_form.php?edit='.$temp['id'].'&amp;sag_id='.$id.'\'"';
														echo '
														<tr>
																	<td '.$on_click.'>'.$temp['beskrivelse'].'</td>
																	<td width="50">
																					<form method="post" action="template_list.php?sag_id='.(int)$id.'" style="margin:0" onsubmit="return confirm('.htmlspecialchars(jsString([findtekst('3248|Er du sikker på du vil slette denne', $sprog_id), '?']), ENT_QUOTES, 'UTF-8').');">
																									<input type="hidden" name="csrf_token" value="'.htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES).'">
																									<button type="submit" name="delete" value="'.(int)$temp['id'].'" class="button red small" title="'.findtekst('3247|Slet denne skabelon', $sprog_id).'">'.findtekst('1099|Slet', $sprog_id).'</button>
																					</form>
																	</td>
																	<td '.$on_click.' width="50">
																					<a href="template_form.php?edit='.$temp['id'].'&amp;sag_id='.$id.'" class="button green small" title="'.findtekst('3249|Ret denne skabelon', $sprog_id).'">'.findtekst('2399|Ret', $sprog_id).'</a>
																	</td>
														</tr>
														';
													}
												}else{
												echo '
												<tr>
													<td colspan="3"><i>'.findtekst('3250|Der er ingen skabeloner', $sprog_id).'</i></td>
												</tr>';
												}
                        echo '</table>';
                        if(isset($error)) echo $error;
                        ?>
                    
                </div><!-- end of content -->

            </div><!-- end of maincontent -->

        </div><!-- end of wrapper -->  
        <!-- <div id="footer"><p>Pluder | Pluder</p></div> -->
    </body>
</html>
