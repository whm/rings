<?PHP
// -------------------------------------------------------------
// picture_dup_check.php
// author: Bill MacAllister
// date: August 2025-2026

// Open a session, connect to the database, load convenience routines,
// and initialize the message area.
require('inc_ring_init.php');
require('inc_maint_check.php');

##############################################################################
# Subroutines
##############################################################################

# ------------------------------------------------------------------------
# Get the raw size of an image

function get_size(int $pid) {
    global $CONF;
    global $DBH;

    $return_size = 0;

    $sel = 'SELECT raw_picture_size FROM pictures_information';
    $sel .= " WHERE pid = $pid";
    if ($CONF['debug']) {
        sys_msg($sel);
    }

    $result = $DBH->query($sel);
    if ($result) {
        if ($row = $result->fetch_array(MYSQLI_ASSOC)) {
            $return_size = $row['raw_picture_size'];
        }
    }

    return $return_size;
}

##############################################################################
# Main Routine
##############################################################################
?>

<html>
<head>
<title>Duplicate Check</title>
<?php require('inc_page_head.php'); ?>
<?php require('inc_page_style_rings.php');?>

<!-- ----------------------------------------------------------------- -->
<!-- Select all leaf duplicates -->
<script>
function leafAll(source) {
    document.querySelectorAll('input[type="checkbox"][name^="in_root_"]')
        .forEach(function(checkbox) {
            checkbox.checked = false;
        });

    document.querySelectorAll('input[type="checkbox"][name^="in_leaf_"]')
        .forEach(function(checkbox) {
            checkbox.checked = source.checked;
        });

    document.getElementById('in_root_all').checked = false;
}

<!-- ----------------------------------------------------------------- -->
<!-- Select all root duplicates -->

function rootAll(source) {
    document.querySelectorAll('input[type="checkbox"][name^="in_leaf_"]')
        .forEach(function(checkbox) {
            checkbox.checked = false;
        });

    document.querySelectorAll('input[type="checkbox"][name^="in_root_"]')
        .forEach(function(checkbox) {
            checkbox.checked = source.checked;
        });

    document.getElementById('in_leaf_all').checked = false;
}
</script>

</head>

<body bgcolor="#eeeeff">

<?php
$thisTitle = 'Fuzzy Duplicate Check';
require ('page_top.php');
?>

<p align="left">

This page displays the results of a scan comparing image hash
values using hamming techniques.  If no duplicates are detected
this page will be mostly blank.  The hash values used compare
intensity levels of the images after they have been converted to
black and white images.
</p>

<p align="left">
This is a potentially dangerous operation since all references
and all picture files are deleted from the Rings database.
Use with care.
</p>

<div align="center">
<form method="post" action="<?php print $_SERVER['PHP_SELF'];?>">
  <input type="submit" name="in_button_refresh" value="Refresh">
</form>
</div>
<?php sys_display_msg(); ?>

<?php

$sel = 'SELECT * FROM picture_dups  ORDER BY root_pid, leaf_pid';
if ($CONF['debug']) {
    sys_msg($sel);
}

$result = $DBH->query($sel);
if ($result) {
    $cnt    = 0;
    while ($row = $result->fetch_array(MYSQLI_ASSOC)) {
?>
<form method="post" action="picture_dup_check_action.php">
<table border="1">
<?php if ($cnt == 0) { ?>
  <tr>
    <th colspan="3" align="center">
      Root
      <input type="checkbox" id="in_root_all" onclick="rootAll(this)">
    </th>
    <th colspan="3" align="center">
      Leaf
      <input type="checkbox" id="in_leaf_all" onclick="leafAll(this)">
    </th>
  </tr>
<?php } ?>
  <tr>
    <th>Delete</th>
    <th>PID</th>
    <th>Picture</th>
    <th>Picture</th>
    <th>PID</th>
    <th>Leaf</th>
  </tr>
<?php
        $root_pid  = $row['root_pid'];
        $leaf_pid  = $row['leaf_pid'];
        $root_size = get_size($root_pid);
        $leaf_size = get_size($leaf_pid);
        $root_links = get_link_count($root_pid);
        $leaf_links = get_link_count($leaf_pid);
        
        $rootDel =  '<input type="checkbox"';
        $rootDel .= ' name="in_root_' . $cnt . '"';
        $rootDel .= ' value="delete">' . "\n";
        $rootDel .= '<input type="hidden"';
        $rootDel .= ' name="in_root_pid_' . $cnt . '"';
        $rootDel .= ' value="' . $root_pid . '">' . "\n";
        $rootImg = '<img src="display.php';
        $rootImg .= '?in_pid=' . $root_pid;
        $rootImg .= '&in_size=' . $CONF['index_size'];
        $rootImg .= '">';

        $leafDel =  '<input type="checkbox"';
        $leafDel .= ' name="in_leaf_' . $cnt .'"';
        $leafDel .= ' value="delete">' . "\n";
        $leafDel .= '<input type="hidden"';
        $leafDel .= ' name="in_leaf_pid_' . $cnt . '"';
        $leafDel .= ' value="' . $leaf_pid . '">' . "\n";
        $leafImg = '<img src="display.php';
        $leafImg .= '?in_pid=' . $leaf_pid;
        $leafImg .= '&in_size=' . $CONF['index_size'];
        $leafImg .= '">';

        $root_href = '<a href="picture_maint.php?in_pid='
                   . $root_pid
                   . '" target="_blank">' . $root_pid . '</a>';
        $leaf_href = '<a href="picture_maint.php?in_pid='
                   . $leaf_pid
                   . '" target="_blank">' . $leaf_pid . '</a>';

        echo "  <tr>\n";
        echo '    <td align="center">' . $rootDel . "</td>\n";
        echo '    <td align="center">'
            . $root_href
            . '</br>size:' . number_format($root_size) . ' '
            . "</br>links: $root_links</td>\n";
        echo '    <td>' . $rootImg . "</td>\n";
        echo '    <td>' . $leafImg . "</td>\n";
        echo '    <td align="center">'
            . $leaf_href
            . '</br>size:' . number_format($leaf_size) . ' '
            . "</br>links: $leaf_links</td>\n";
        echo '    <td align="center">' . $leafDel . "</td>\n";
        echo "  </tr>\n";
        $cnt++;
    }
    echo "</table>\n";
    echo '<input type="submit" name="in_button_update"';
    echo ' value="Delete Selected">' . "\n";
    echo '<input type="hidden" name="in_picture_cnt"';
    echo ' value="' . $cnt . '">' . "\n";
    echo '<input type="hidden" name="in_next"';
    echo ' value="' . basename($_SERVER['SCRIPT_FILENAME']) . '">'
                    . "\n";
    echo "</form>\n";
}

if ($cnt == 0) {
    echo "<br/><font color=\"#ff0000\">No duplicates found!</font>\n";
}

if (!empty($_SESSION['msg'])>0) {
    echo '<p>'.$_SESSION['msg']."\n";
    $_SESSION['msg'] = '';
}
?>

<?php require('page_bottom.php'); ?>
</body>
</html>
