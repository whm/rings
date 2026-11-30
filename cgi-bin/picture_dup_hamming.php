<?PHP
// -------------------------------------------------------------
// picture_dup_check.php
// author: Bill MacAllister
// date: August 2025-2026

// Open a session, connect to the database, load convenience routines,
// and initialize the message area.
require('inc_ring_init.php');
require('inc_maint_check.php');

// Form or URL inputs
$in_start         = get_request('in_start', $_SESSION['dup_start']);
$in_limit         = get_request('in_limit', $_SESSION['dup_limit']);
$in_timedout      = get_request('in_timedout');
$in_button_refesh = get_request('in_button_refresh');
$in_button_update = get_request('in_button_update');

if ($in_timedout) {
    $in_start = $_SESSION['dup_start'];
} else {
    $_SESSION['dup_start'] = $in_start;
}
$_SESSION['dup_limit'] = $in_limit;

##############################################################################
# Subroutines
##############################################################################

# ------------------------------------------------------------------------
# Check to see if we are about to run out of time

function approaching_timeout(int $margin = 5): bool {
    $max_time = (int) ini_get('max_execution_time');
    if ($max_time == 0) {
        return false;
    }
    $elapsed = microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'];
    return $elapsed >= ($max_time - $margin);
}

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

This scan for duplicates is looser than checking the signatures
of the images.  When signatures are used for duplicate checking
the images must match byte for byte.  This check uses hashes
that compare intensity leves of the images after they have been
converted to black and white.
</p>

<p align="left">
This check is very time consuming and will likely timeout.  The
Refresh button can be used to step through the images.
</p>

<p align="left">
This is a potentially dangerous operation since all references
and all picture files are deleted from the Rings database.
Use with care.
</p>

<div align="center">
<form method="post" action="<?php print $_SERVER['PHP_SELF'];?>">
  <input type="submit" name="in_button_refresh" value="Refresh">
  </br>
  Start: <input type="text" name="in_start" value="<?php print $in_start; ?>">
  </br>
  Limit: <input type="text" name="in_limit" value="<?php print $in_limit; ?>">
</form>
</div>
<?php sys_display_msg(); ?>

<?php
# Scan selected images
$timeout = 0;
if (!empty($in_start) && $in_start > 0) {
    if (empty($in_limit)) {
        $in_limit = 1;
    }
    $sel = 'SELECT pid, raw_picture_size FROM pictures_information';
    $sel .= " WHERE pid >= $in_start";
    $sel .= ' AND raw_ahash IS NOT NULL';
    $sel .= ' AND raw_dhash IS NOT NULL';
    $sel .= ' AND raw_phash IS NOT NULL';
    $sel .= ' ORDER BY pid';
    $sel .= " LIMIT 0,$in_limit";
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
  <tr>
    <th>Delete</th>
    <th>PID</th>
    <th>Picture</th>
    <th>Picture</th>
    <th>PID</th>
    <th>Leaf</th>
  </tr>
<?php
            $seen_list = array();
            while ($row = $result->fetch_array(MYSQLI_ASSOC)) {
                $root_pid  = $row['pid'];
                $root_size = $row['raw_picture_size'];
                $leaf_list = dup_hamming($root_pid);
                if (approaching_timeout()) {
                    sys_err("Execution time limit exceeded at $root_pid");
                    sys_msg("Next Refresh will start at $root_pid");
                    $_SESSION['dup_start'] = $root_pid;
                    $timeout = 1;
                    break;
                }
                if (empty($leaf_list)) {
                    continue;
                }
                $timeout = 0;
                foreach($leaf_list as $leaf_pid) {
                    $seen_id = $root_pid . '|' . $leaf_pid;
                    if ($root_pid > $leaf_pid) {
                        $seen_id = $leaf_pid . '|' . $root_pid;
                    }
                    if (isset($seen_list[$seen_id])) {
                        continue;
                    }
                    $leaf_size           = get_size($leaf_pid);
                    $seen_list[$seen_id] = 1;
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
                        . "</br>size:$root_size</td>\n";
                    echo '    <td>' . $rootImg . "</td>\n";
                    echo '    <td>' . $leafImg . "</td>\n";
                    echo '    <td align="center">'
                        . $leaf_href
                        . "</br>size:$leaf_size</td>\n";
                    echo '    <td align="center">' . $leafDel . "</td>\n";
                    echo "  </tr>\n";
                    $cnt++;
                }
            }
            echo "</table>\n";
            echo '<input type="submit" name="in_button_update"';
            echo ' value="Delete Selected">' . "\n";
            echo '<input type="hidden" name="in_picture_cnt"';
            echo ' value="' . $cnt . '">' . "\n";
            echo '<input type="hidden" name="in_next"';
            echo ' value="' . basename($_SERVER['SCRIPT_FILENAME']) . '">'
                            . "\n";
            echo '<input type="hidden" name="in_timedout"';
            echo ' value="' . $timeout . '">' . "\n";
            echo "</form>\n";
            if ($timeout > 0) {
                break;
            }
        }
    }
}

if ($cnt == 0) {
    echo "<font color=\"#ff0000\">No duplicates found!</font>\n";
}

if (!empty($_SESSION['msg'])>0) {
    echo '<p>'.$_SESSION['msg']."\n";
    $_SESSION['msg'] = '';
}
?>

<?php require('page_bottom.php'); ?>
</body>
</html>
