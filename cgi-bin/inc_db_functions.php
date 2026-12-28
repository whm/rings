<?php
// Useful database functions

//-------------------------------------------------------------
// accept a uploaded file and store it

function accept_and_store($file_id, $in_pid) {

    global $CONF;
    global $DBH;

    if (!is_array($_FILES[$file_id])) {
        sys_err("Unknown problem uploading file");
        return 1;
    }

    if ($_FILES[$file_id]['error'] == UPLOAD_ERR_OK) {
        sys_msg('file uploaded');
    } elseif ($_FILES[$file_id]['error'] == UPLOAD_ERR_INI_SIZE) {
        sys_err('File exceeds the upload_max_filesize in php.ini');
        return 1;
    } elseif ($_FILES[$file_id]['error'] == UPLOAD_ERR_FORM_SIZE) {
        sys_err('File exceeds the MAX_FILE_SIZE directive');
        return 1;
    } elseif ($_FILES[$file_id]['error'] == UPLOAD_ERR_PARTIAL) {
        sys_err('File partially uploaded ... update abandonded');
        return 1;
    } elseif ($_FILES[$file_id]['error'] == UPLOAD_ERR_ERR_NO_FILE) {
        sys_err('No file was uploaded');
        return 1;
    } elseif ($_FILES[$file_id]['error'] == UPLOAD_ERR_NO_TMP_DIR) {
        sys_err('Missing temporary folder');
        return 1;
    } elseif ($_FILES[$file_id]['error'] == UPLOAD_ERR_CANT_WRITE) {
        sys_err('Failed to write file to disk');
        return 1;
    } elseif ($_FILES[$file_id]['error'] == UPLOAD_ERR_EXTENSION) {
        sys_err('A PHP extension stopped the file upload');
        return 1;
    } else {
        sys_err('Unknown upload error ' . $_FILES[$file_id]['error']);
        return 1;
    }

    if ($in_pid == 0) {
        $pid = get_next('pid');
        $picture_lot = 'upload/' . date('Y-m-d');
    } else {
        $pid = $in_pid;
        $picture_lot = get_picture_lot($pid);
        if (empty($picture_lot)) {
            sys_err("Picture lot not found for $pid");
            return 1;
        }
    }

    $tmp_file  = $_FILES[$file_id]['tmp_name'];
    $mime_type = mime_content_type($tmp_file);
    $file_type = validate_mime_type($mime_type);
    if (!$file_type) {
        sys_err("Upload of $mime_type files not allowed");
        return 1;
    }

    $original_file      = $_FILES[$file_id]["name"];
    $content_type       = $_FILES[$file_id]["type"];
    $original_file_size = $_FILES[$file_id]["size"];
    $a_date  = date("Y-m-d H:i:s");
    $z = strrpos ($original_file, ".");
    $tmp = substr ($original_file, 0, $z);

    $the_file_contents = file_get_contents($tmp_file);

    list($pic_dir, $pic_file)
        = picture_path ($picture_lot, 'raw', $pid, $file_type);
    if (!file_exists($pic_dir)) {
        if (!@mkdir($pic_dir, 0775, true)) {
            $this_error = error_get_last();
            sys_err("Problem creating $pic_dir: $this_error");
            return 1;
        }
    }
    $bytes_written = file_put_contents($pic_file, $the_file_contents);
    if ($bytes_written == 0) {
        sys_err("Problem writing to $pic_file");
        return 1;
    }
    sys_msg("$bytes_written bytes written to $pic_file for $pid");

    $raw_size = strlen($the_file_contents);

    $cmd = 'INSERT INTO pictures_information SET ';
    $cmd .= 'pid = ?, ';
    $cmd .= 'source_file = ?, ';
    $cmd .= 'picture_lot = ?, ';
    $cmd .= 'file_name = ?, ';
    $cmd .= 'raw_picture_size = ?, ';
    $cmd .= 'picture_date = NOW(), ';
    $cmd .= 'date_last_maint = NOW(), ';
    $cmd .= 'date_added = NOW() ';
    $cmd .= 'ON DUPLICATE KEY UPDATE ';
    $cmd .= 'raw_picture_size = ?, ';
    $cmd .= 'date_last_maint = NOW() ';
    if (!$sth = $DBH->prepare($cmd)) {
        sys_err('Prepare failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $cmd");
        return 1;
    }
    $sth->bind_param(
        'isssii',
        $pid,
        $original_file,
        $picture_lot,
        $original_file,
        $raw_size,
        $raw_size
    );
    if (!$sth->execute()) {
        sys_err('Execute failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $cmd");
        return 1;
    }
    $sth->close();
    msg_okay("pictures_information table updated for $pid");

    $cmd = 'INSERT INTO picture_details SET ';
    $cmd .= "size_id = 'raw', ";
    $cmd .= 'pid = ?, ';
    $cmd .= 'filename = ?, ';
    $cmd .= 'mime_type = ?, ';
    $cmd .= 'size = ?, ';
    $cmd .= 'date_last_maint = NOW(), ';
    $cmd .= 'date_added = NOW() ';
    $cmd .= 'ON DUPLICATE KEY UPDATE ';
    $cmd .= 'mime_type = ?, ';
    $cmd .= 'size = ?, ';
    $cmd .= 'date_last_maint = NOW() ';
    if (!$sth = $DBH->prepare($cmd)) {
        sys_err('Prepare failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $cmd");
        return 1;
    }
    $sth->bind_param('issisi',
                     $pid,
                     $original_file,
                     $mime_type,
                     $raw_size,
                     $mime_type,
                     $raw_size);
    if (!$sth->execute()) {
        sys_err('Execute failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $cmd");
        return 1;
    }
    $sth->close();
    msg_okay("picture_details table updated for $pid");

    unlink ($tmp_file);
    queue_action_set($pid, 'SIZE');
    msg_okay("pictures_action_queue table updated for $pid");

    echo msg_okay("$pid uploaded.");
    echo '<a href="picture_maint.php?in_pid=' . $pid . '" '
      . 'target="_blank">Update Picture Details.</a>';

    return;
}

//-------------------------------------------------------------
// Calculate the weight average grade for a picture

function calculate_picture_grade ($this_pid) {
    global $DBH;

    $pic_grade = 'A';
    if (empty($this_pid) || $this_pid == 0) {
        return $pic_grade;
    }

    $grade_cnt = array();

    $sel = 'SELECT grade, avg(grade) avg ';
    $sel .= 'FROM picture_comments_grades ';
    $sel .= "WHERE pid = $this_pid";
    $result = $DBH->query ($sel);
    if ($result) {
        while ($grade_row = $result->fetch_array(MYSQLI_ASSOC)) {
            $grade_cnt[ $grade_row['grade'] ] = $grade_row['avg'];
        }
    }

    $sel = 'SELECT grade ';
    $sel .= 'FROM pictures_information ';
    $sel .= "WHERE pid = $this_pid";
    $result = $DBH->query ($sel);
    if ($result) {
        if ($info_row = $result->fetch_array(MYSQLI_ASSOC)) {
            if (array_key_exists('grade', $info_row)) {
                $this_grade = $info_row['grade'];
                if (array_key_exists($this_grade, $grade_cnt)) {
                    $grade_cnt[$this_grade] += 1;
                } else {
                    $grade_cnt[$this_grade] = 1;
                }
            } else {
                $grade_cnt['A'] = 1;
            }
        }
    }

    $wgt = array();
    $wgt['A'] = 3;
    $wgt['B'] = 2;
    $wgt['C'] = 1;
    $cnt = 0;
    $val = 0;
    foreach ($grade_cnt as $g => $c) {
        if (array_key_exists($g, $wgt)) {
            $cnt += $grade_cnt[$g];
            $val += $grade_cnt[$g] * $wgt[$g];
        }
    }
    if ($cnt > 0) {
        $pic_val = round($val / $cnt);
        if ($pic_val < 0) {
            $pic_val = $wgt['C'];
        }
        if ($pic_val > 0) {
            $pic_val = $wgt['A'];
        }
        foreach ($wgt as $g => $w) {
            if ($pic_val == $w) {
                $pic_grade = $g;
                break;
            }
        }
    }

    return $pic_grade;
}

//-------------------------------------------------------------
// Delete picture entries from the database

function db_delete_picture ($this_pid) {
    global $DBH;

    $del_tables = array();

    $del_tables[] = 'picture_comments_grades';
    $del_tables[] = 'picture_grades';
    $del_tables[] = 'picture_rings';
    $del_tables[] = 'picture_details';
    $del_tables[] = 'pictures_information';

    foreach ($del_tables as $this_table) {
        $sel = "SELECT count(*) as cnt FROM $this_table WHERE pid = ?";
        if (!$stmt = $DBH->prepare($sel)) {
            sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
            continue;
        }
        $stmt->bind_param('i', $this_pid);
        if (!$stmt->execute()) {
            sys_err('ERROR: ' . $DBH->error . '(' . $DBH->errno . ') ');
            sys_err("INFO: $cmd");
            continue;
        }
        $stmt->bind_result($z);
        $cnt = 0;
        if ($stmt->fetch()) {
            $cnt = $z;
        }
        $stmt->close();
        if ($cnt < 1) {
            continue;
        }

        $sql_cmd = "DELETE FROM $this_table WHERE pid=$this_pid ";
        $result = $DBH->query($sql_cmd);
        if ($result) {
            sys_msg("Picture '$this_pid' deleted from $this_table.");
        } else {
            sys_err("Problem deleting $this_pid from $this_table");
            sys_err("Problem SQL: $sql_cmd");
        }
    }

    # Delete any duplicate entries
    $this_table = 'picture_dups';
    $sql_cmd = 'DELETE FROM picture_dups ';
    $sql_cmd .= 'WHERE root_pid=? ';
    $sql_cmd .= 'OR leaf_pid=? ';
    if (!$sth = $DBH->prepare($sql_cmd)) {
        sys_err('Prepare failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $sql_cmd");
        return 1;
    }
    $sth->bind_param('ii', $this_pid, $this_pid);
    if (!$sth->execute()) {
        sys_err('Execute failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $sql_cmd");
        return 1;
    }
    $sth->close();
    msg_okay("pictures_dups entries deleted for $this_pid");
        
    return;
}

//-------------------------------------------------------------
// File files that exist for a given PID

function db_find_files ($this_pid) {
    global $DBH;

    $file_list = [];
    $pic_sizes = [];
    $pic_types = [];
    $pic_lot = '';

    $sel = 'SELECT file_type FROM picture_types';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    if (!$stmt->execute()) {
        sys_err('ERROR: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("INFO: $sel");
        return;
    }
    $stmt->bind_result($z);
    while ($stmt->fetch()) {
        $pic_types[] = $z;
    }
    $stmt->close();

    $sel = 'SELECT size_id FROM picture_sizes';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    if (!$stmt->execute()) {
        sys_err('ERROR: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("INFO: $sel");
        return;
    }
    $stmt->bind_result($z);
    while ($stmt->fetch()) {
        $pic_sizes[] = $z;
    }
    $stmt->close();

    $sel = "SELECT picture_lot FROM pictures_information WHERE pid = ?";
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_param('i', $this_pid);
    if (!$stmt->execute()) {
        sys_err('ERROR: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("INFO: $sel");
        return;
    }
    $stmt->bind_result($z);
    if ($stmt->fetch()) {
        $this_lot = $z;
    } else {
        return;
    }
    $stmt->close();

    foreach ($pic_types as $this_type) {
        foreach ($pic_sizes as $this_size) {
            list($pic_dir, $pic_file)
                = picture_path ($this_lot, $this_size, $this_pid, $this_type);
            if (file_exists($pic_file)) {
                $file_list[] = $pic_file;
            }
        }
    }

    return $file_list;
}

//-------------------------------------------------------------
// Delete picture files for a given picture

function db_delete_files ($this_pid) {

    $file_list = db_find_files($this_pid);
    foreach($file_list as $f) {
        unlink($f);
    }

    return $file_list;
}

//-------------------------------------------------------------
// Get the field names for a given table

function get_fld_names ($this_table) {
    global $DBH;

    $sel = "SELECT * FROM $this_table LIMIT 0,1";
    $result = $DBH->query ($sel);
    $names = array();
    if ($result) {
        $fld_cnt = $result->field_count;
        for ($i=0; $i<$fld_cnt; $i++) {
            $fld_info = $result->fetch_field_direct($i);
            $db_fld   = $fld_info->name;
            $names[] = $db_fld;
        }
    }
    return $names;
}

//-------------------------------------------------------------
// Duplicate SQL - return SQL that will selection duplicates
//     based on the meta data store in the database.  If a
//     picture id is specified then the SQL selects only root
//     pid matches.

function dup_sql ($pid = null) {

    $sel = 'SELECT root.pid rootpid';
    $sel .= ', leaf.pid leafpid';
    $sel .= ', root.raw_signature rootsignature';
    $sel .= ', leaf.raw_signature leafsignature';
    $sel .= ' FROM pictures_information root';
    $sel .= ' LEFT OUTER JOIN pictures_information leaf';
    $sel .= ' ON root.pid != leaf.pid';
    $sel .= ' AND root.raw_signature = leaf.raw_signature';
    $sel .= ' WHERE leaf.pid IS NOT NULL';
    $sel .= ' AND root.pid < leaf.pid';
    if (isset($pid) && !empty($pid)) {
        $sel .= ' AND root.pid = "$pid"';
    }
    $sel .= ' order by rootpid, leafpid';

    return $sel;
}

//-------------------------------------------------------------
// Validate hash values for a hamming comparition

function validate_hamming ($hash1, $hash2) :int {
    $err = 0;
    if (empty($hash1)) {
        sys_err('Empty hash1');
        $err = 1;
    }
    if (empty($hash2)) {
        sys_err('Empty hash2');
        $err = 1;
    }
    if (strlen($hash1) !== strlen($hash2)) {
        sys_err("Hash lengths do not match ($hash1) ($hash2)");
        $err = 1;
    }
    return $err;
}

//-------------------------------------------------------------
// Return the hamming distance between two hash values.

function get_hamming ($hash1, $hash2) :int {

    if (strlen($hash1) !== strlen($hash2)) {
        throw new InvalidArgumentException(
            "Hash lengths must match"
        );
    }

    # If anything bad happens make sure that the distance
    # signals that there is no match.
    $distance = 0;

    for ($i = 0; $i < strlen($hash1); $i++) {
        $xor = hexdec($hash1[$i]) ^ hexdec($hash2[$i]);

        // Count differing bits in this hex digit
        while ($xor) {
            $distance++;
            $xor &= $xor - 1;
        }
    }

    return $distance;
}

//-------------------------------------------------------------
// Return a list of pid's that have a hamming distance of 0 for
// any of the three raw hashes stored in the database.

function dup_hamming (int $pid) {

    global $CONF;
    global $DBH;

    $pid_list = array();

    $sel = 'SELECT pid, raw_ahash, raw_dhash, raw_phash ';
    $sel .= ' FROM pictures_information ';
    $sel .= ' WHERE raw_ahash IS NOT NULL ';
    $sel .= ' AND raw_dhash IS NOT NULL ';
    $sel .= ' AND raw_phash IS NOT NULL ';

    # Get the root hash values
    $pic_sel = $sel . ' AND pid = ? ';
    if (!$pic_stmt = $DBH->prepare($pic_sel)) {
        sys_err('Prepare failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $pic_sel");
        return;
    }
    $pic_stmt->bind_param('i', $pid);
    if (!$pic_stmt->execute()) {
        sys_err('Execute failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $pic_sel");
        return;
    }
    $pic_stmt->store_result();
    if ($pic_stmt->num_rows == 0) {
        sys_err("Root PID lookup failed for $pid");
        return;
    }

    $pic_stmt->bind_result($root_pid, $root_ahash, $root_dhash, $root_phash);
    if ($pic_stmt->fetch() !== true) {
        sys_err('Fetch failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Error: Problem retrieving hash values for $pid");
        return;
    }
    $pic_stmt->free_result();
    $pic_stmt->close();

    # Step through all of the pictures looking for duplicates
    $leaf_sel = "$sel AND pid > ?";
    if (!$stmt = $DBH->prepare($leaf_sel)) {
        sys_err('Prepare failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $leaf_sel");
        return;
    }
    $stmt->bind_param('s', $pid);
    if (!$stmt->execute()) {
        sys_err('Execute failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $leaf_sel");
        return;
    }
    $stmt->bind_result($leaf_pid, $ahash, $dhash, $phash);
    while ($stmt->fetch()) {
        if (validate_hamming($root_ahash, $ahash)) {
            sys_err("Error in ahash for $leaf_pid, SKIPPING");
            continue;
        }
        if (get_hamming ($root_ahash, $ahash) > 0) {
            continue;
        }

        if (validate_hamming($root_dhash, $dhash)) {
            sys_err("Error in dhash for $leaf_pid, SKIPPING");
            continue;
        }
        if (get_hamming ($root_dhash, $dhash) > 0) {
            continue;
        }

        if (validate_hamming($root_phash, $phash)) {
            sys_err("Error in phash for $leaf_pid, SKIPPING");
            continue;
        }
        if (get_hamming ($root_phash, $phash) > 0) {
            continue;
        }
        $pid_list[] = $leaf_pid;
    }
    $stmt->close();
    return $pid_list;
}

//-------------------------------------------------------------
// Return a the count of links for a given pid

function get_link_count (int $pid) {

    global $CONF;
    global $DBH;

    $cnt = 0;
    
    $pic_sel = 'SELECT count(*) ';
    $pic_sel .= ' FROM picture_rings ';
    $pic_sel .= ' WHERE pid = ? ';
    $pic_sel .= " AND uid != 'new'";

    if (!$pic_stmt = $DBH->prepare($pic_sel)) {
        sys_err('Prepare failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $pic_sel");
        return;
    }
    $pic_stmt->bind_param('i', $pid);
    if (!$pic_stmt->execute()) {
        sys_err('Execute failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $pic_sel");
        return;
    }
    $pic_stmt->store_result();
    if ($pic_stmt->num_rows == 0) {
        return 0;
    }

    $pic_stmt->bind_result($cnt);
    if ($pic_stmt->fetch() !== true) {
        sys_err('Fetch failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Error: Problem retrieving link count for $pid");
        return 0;
    }
    $pic_stmt->free_result();
    $pic_stmt->close();

    return $cnt;
}

//-------------------------------------------------------------
// Copy the links for one pid to another pid

function db_link_copy (int $src_pid, int $dest_pid) {

    global $CONF;
    global $DBH;

    $pic_sel = 'SELECT uid ';
    $pic_sel .= ' FROM picture_rings ';
    $pic_sel .= ' WHERE pid = ? ';
    $pic_sel .= " AND uid != 'new'";

    if (!$pic_stmt = $DBH->prepare($pic_sel)) {
        sys_err('Prepare failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $pic_sel");
        return;
    }
    $pic_stmt->bind_param('i', $src_pid);
    if (!$pic_stmt->execute()) {
        sys_err('Execute failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $pic_sel");
        return;
    }
    $pic_stmt->bind_result($src_uid);
    while ($pic_stmt->fetch()) {
            $cmd = 'INSERT INTO picture_rings SET ';
            $cmd .= 'uid = ?, ';
            $cmd .= 'pid = ?, ';
            $cmd .= 'ON DUPLICATE KEY UPDATE ';
            $cmd .= 'date_last_maint = NOW() ';
            if (!$cmd_sth = $DBH->prepare($cmd)) {
                sys_err('Prepare failed: ' . $DBH->error
                        . '(' . $DBH->errno . ') ');
                sys_err("Problem statement: $cmd");
                return;
            }
            $cmd_sth->bind_param('si', $src_uid, $dest_pid);
            if (!$cmd_sth->execute()) {
                sys_err('Execute failed: ' . $DBH->error
                        . '(' . $DBH->errno . ') ');
                sys_err("Problem statement: $cmd");
                return ;
            }
            $cmd_sth->close();
            msg_okay("picture_rings with $uid/$dest_pid");
    }
    $pic_stmt->close();

    return;
}

//-------------------------------------------------------------
// get the next id

function get_next ($id) {

    global $DBH;
    global $warn, $em;

    $return_number = 0;

    $sel = "SELECT next_number FROM next_number WHERE id = ? ";
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err('Prepare failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $sel");
        return;
    }
    $stmt->bind_param('s', $id);
    if (!$stmt->execute()) {
        sys_err('Execute failed: ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $sel");
        return;
    }
    $stmt->bind_result($z);
    if ($stmt->fetch()) {
        $return_number = $z;
    }
    $stmt->close();

    if ($return_number > 0) {
        $nxt = $return_number + 1;
        $cmd = 'UPDATE next_number SET next_number=? WHERE id = ? ';
        if (!$stmt = $DBH->prepare($cmd)) {
            sys_err('Prepare fail: ' . $DBH->error . '(' . $DBH->errno . ') ');
            sys_err("Problem statement: $cmd");
            return;
        }
        $stmt->bind_param('is', $nxt, $id);
        $stmt->execute();
        if (!$stmt->execute()) {
            sys_err('Execute failed: (' . $DBH->errno . ') ' . $DBH->error);
            return;
        }
        $stmt->close();
    } else {
        $nxt = 1;
        $cmd = 'INSERT INTO  next_number (id,next_number) VALUES (?, ?) ';
        if (!$stmt = $DBH->prepare($cmd)) {
            sys_err('Prepare fail: ' . $DBH->error . '(' . $DBH->errno . ') ');
            sys_err("Problem statement: $cmd");
            return;
        }
        $stmt->bind_param('si', $id, $nxt);
        $stmt->execute();
        if (!$stmt->execute()) {
            sys_err('Execute failed: (' . $DBH->errno . ') ' . $DBH->error);
            return;
        }
        $return_number = $nxt;
    }

    return $return_number;

}

//-------------------------------------------------------------
// Get the next or previous pid

function get_bounding_pid ($this_type, $this_pid) {

    global $CONF;
    global $DBH;
    global $warn, $em;

    $return_pid = 1;

    $sel = 'SELECT pid FROM pictures_information';
    if ($this_type == 'previous') {
        $sel .= ' WHERE pid < ? ORDER BY pid DESC';
    } else {
        $sel .= ' WHERE pid > ? ORDER BY pid ';
    }
    $sel .= ' LIMIT 0,1 ';
    if ($CONF['debug']) {
        syslog(LOG_DEBUG, $sel);
    }
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_param('i', $this_pid);
    $stmt->execute();
    $stmt->bind_result($p1);
    if ($stmt->fetch()) {
        $return_pid = $p1;
    }
    $stmt->close();

    return $return_pid;

}

//-------------------------------------------------------------
// Get the mime type and file extension for a picture

function get_picture_type ($pid, $id) {
    global $DBH;
    global $CONF;

    # Defaults
    $file_type = '';
    $mime_type = 'application/octet-stream';

    $sel = "SELECT mime_type, filename ";
    $sel .= "FROM picture_details ";
    $sel .= 'WHERE pid = ? ';
    if ($CONF['debug']) {
        sys_msg("DEBUG: $sel");
    }
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        sys_err("Problem statement: $sel");
        return;
    }
    $stmt->bind_param('i', $pid);
    $stmt->execute();
    $stmt->bind_result($p1, $p2);

    if ($stmt->fetch()) {
        $mime_type = $p1;
        $filename  = $p2;
        $file_type = pathinfo($filename, PATHINFO_EXTENSION);
    }
    $stmt->close();

    return array($mime_type, $file_type);
}

//-------------------------------------------------------------
// Look up the dimentions for a picture given the size id

function lookup_pic_dimen($pid, $sid) {

    global $CONF;
    global $DBH;

    if (empty($pid)) {
        sys_err('Empty pid sent to lookup_pic_dimen');
        return;
    }
    if (empty($sid)) {
        $size = $CONF['display_size'];
    }

    $this_height = 0;
    $this_width = 0;

    $sel = 'SELECT p.height, p.width ';
    $sel .= "FROM picture_details p ";
    $sel .= 'WHERE p.pid = ? ';
    $sel .= 'AND p.size_id = ? ';
    if (!$sth = $DBH->prepare($sel)) {
        sys_err('Prepare failed ' . $DBH->error . '(' . $DBH->errno . ') ');
        sys_err("Problem statement: $sel");
        return;
    }
    $sth->bind_param('is', $pid, $size);
    if (!$sth->execute()) {
        sys_err('Execute failed ($rname): '
                . $DBH->error . '(' . $DBH->errno . ')');
        sys_err("Problem statement: $cmd");
        return;
    }
    $sth->bind_result($p1, $p2);
    if ($sth->fetch()) {
        $this_height = $p1;
        $this_width  = $p2;
    }
    $sth->close();
    return array($this_width, $this_height);
}

//-------------------------------------------------------------
// Validate the size and return raw if not found

function validate_size ($id) {

    global $DBH;
    global $CONF;

    $this_size = '';
    $this_description = '';
    $sel = 'SELECT size_id,'
        . 'description '
        . 'FROM picture_sizes '
        . 'WHERE (size_id = ? OR description = ?) ';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
    }
    $stmt->bind_param('ss', $id, $id);
    $stmt->execute();
    $stmt->bind_result($p1, $p2);
    if ($stmt->fetch()) {
        $sz_id    = $p1;
        $sz_desc  = $p2;
    }
    $stmt->close();

    return array($sz_id, $sz_desc);
}

//-------------------------------------------------------------
// Validate the file type

function validate_type ($file_type) {

    global $DBH;
    global $CONF;

    $type_found = 0;
    $sel = 'SELECT file_type ';
    $sel .= 'FROM picture_types WHERE file_type = ? ';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
    }
    $stmt->bind_param('s', $file_type);
    $stmt->execute();
    $stmt->bind_result($p1);
    if ($stmt->fetch()) {
        $type_found = 1;
    }
    $stmt->close();

    return $type_found;
}

//-------------------------------------------------------------
// Add entry to the picture action queue

function queue_action_set ($pid, $action) {

    global $DBH;
    global $CONF;

    $sel = 'INSERT INTO picture_action_queue SET ';
    $sel .= 'pid = ?, ';
    $sel .= 'action = ?, ';
    $sel .= "status = 'PENDING', ";
    $sel .= 'date_last_maint = NOW(), ';
    $sel .= 'date_added = NOW() ';
    $sel .= 'ON DUPLICATE KEY UPDATE ';
    $sel .= "status = 'PENDING', ";
    $sel .= 'date_last_maint = NOW() ';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err("Problem SQL: $sel");
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return 1;
    }

    $stmt->bind_param('is', $pid, $action);
    if (!$stmt->execute()) {
        sys_err("Problem SQL: $sel");
        sys_err('Execute failed: (' . $DBH->errno . ') ' . $DBH->error);
        return 1;
    }
    $stmt->close();
    sys_msg("Picture $action update queued for $pid");
    return;
}

//-------------------------------------------------------------
// Check status for a picture

function check_action_queue ($pid) {

    global $DBH;
    global $CONF;

    if (empty($pid)) {
        return;
    }
    $msg = '';

    $sel = 'SELECT action, status, error_text, date_last_maint ';
    $sel .= 'FROM picture_action_queue ';
    $sel .= 'WHERE pid = ? ';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err("Problem SQL: $sel");
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return 1;
    }

    $stmt->bind_param('i', $pid);
    if (!$stmt->execute()) {
        sys_err("Problem SQL: $sel");
        sys_err('Execute failed: (' . $DBH->errno . ') ' . $DBH->error);
        return 1;
    }
    $stmt->bind_result($z1, $z2, $z3, $z4);
    while ($stmt->fetch()) {
        $action          = $z1;
        $status          = $z2;
        $error_text      = $z3;
        $date_last_maint = $z4;
        $msg = "$action queue entry for $pid. Status: $status";
        if (empty($error_text)) {
            sys_msg($msg);
        } else {
            $msg .= ', Error: ' . $error_text;
            sys_err($msg);
        }
    }

    $stmt->close();
    return $msg;
}

//-------------------------------------------------------------
// Check the validity of a mime type and return file type if valid

function validate_mime_type ($mime_type) {

    global $DBH;
    global $CONF;

    $sel = 'SELECT file_type FROM picture_types WHERE mime_type = ? ';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err("Problem SQL: $sel");
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_param('s', $mime_type);
    if (!$stmt->execute()) {
        sys_err("Problem SQL: $sel");
        sys_err('Execute failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_result($p1);
    if ($stmt->fetch()) {
        $picture_type = $p1;
    }
    $stmt->close();

    return $picture_type;
}

//-------------------------------------------------------------
// Get the picture_lot so we know where to put the file

function get_picture_lot ($pid) {

    global $DBH;
    global $CONF;

    $sel = 'SELECT picture_lot FROM pictures_information WHERE pid = ?';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err("Problem SQL: $sel");
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_param('i', $pid);
    if (!$stmt->execute()) {
        sys_err("Problem SQL: $sel");
        sys_err('Execute failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_result($p1);
    if ($stmt->fetch()) {
        $picture_lot = $p1;
    }
    $stmt->close();

    return $picture_lot;
}

//-------------------------------------------------------------
// Get the picture_lot so we know where to put the file
//
// 1. Check if see if the date is unique.  If it is assign a
//    picture sequence of 1.
// 2. Check to see if the combination of picture_date and
//    picture_sequence is unique.  If it is return the picture
//    sequence.
// 3. Search for a new picture sequence for the picture_date.
//    Start from 1 to fill any potential holes in the sequence.

function get_picture_sequence ($picture_date, $picture_sequence) {

    global $DBH;
    global $CONF;

    if (!isset($picture_sequence) || $picture_sequence < 1) {
        $picture_sequence = 1;
    }

    # Check to see if the date is unique
    $sel = 'SELECT count(*) FROM pictures_information ';
    $sel .= 'WHERE picture_date = ?';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err("Problem SQL: $sel");
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_param('s', $picture_date);
    if (!$stmt->execute()) {
        sys_err("Problem SQL: $sel");
        sys_err('Execute failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_result($p1);
    if ($stmt->fetch()) {
        $picture_count = $p1;
    }
    $stmt->close();
    if ($picture_count < 2) {
        return 1;
    }

    # Check to see if the picture_date and picture_sequence are
    # unique
    $sel = 'SELECT count(*) FROM pictures_information ';
    $sel .= 'WHERE picture_date = ? AND picture_sequence = ?';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err("Problem SQL: $sel");
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_param('si', $picture_date, $picture_sequence);
    if (!$stmt->execute()) {
        sys_err("Problem SQL: $sel");
        sys_err('Execute failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_result($p1);
    if ($stmt->fetch()) {
        $picture_count = $p1;
    }
    $stmt->close();
    if ($picture_count < 2) {
        return $picture_sequence;
    }

    # Search for a unique picture_date, picture_sequence combination
    # by incrementing the picture sequence
    $i          = $picture_sequence;
    $loop_limit = 500;
    $search_end = false;
    $sel = 'SELECT count(*) FROM pictures_information ';
    $sel .= 'WHERE picture_date = ? and picture_sequence = ?';
    if (!$stmt = $DBH->prepare($sel)) {
        sys_err("Problem SQL: $sel");
        sys_err('Prepare failed: (' . $DBH->errno . ') ' . $DBH->error);
        return;
    }
    $stmt->bind_param('si', $picture_date, $i);
    while (!$search_end):
        $i++;
        $picture_count = 0;
        if (!$stmt->execute()) {
            sys_err("Problem SQL: $sel");
            sys_err('Execute failed: (' . $DBH->errno . ') ' . $DBH->error);
            return;
        }
        $stmt->bind_result($p1);
        if ($stmt->fetch()) {
            $picture_count = $p1;
        }
        if ($picture_count == 0) {
            $picture_sequence = $i;
            $search_end       = true;
        } else {
            if ($i > $loop_limit) {
                sys_msg('Picture sequence search terminated.  Limit exceeded');
                $search_end = true;
            }
        }
    endwhile;
    $stmt->close();

    return $picture_sequence;
}
?>
