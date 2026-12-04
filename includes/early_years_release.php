<?php
function earlyYearsEnsureReleaseSchema(mysqli $db): void {
    static $ready=false;
    if($ready)return;
    $columns=[];
    $result=$db->query("SHOW COLUMNS FROM early_years_reports");
    if(!$result)throw new RuntimeException('Early Years report storage is unavailable.');
    while($row=$result->fetch_assoc())$columns[$row['Field']]=true;
    $add=[];
    if(!isset($columns['release_status']))$add[]="ADD COLUMN release_status ENUM('draft','submitted','approved','recalled') NOT NULL DEFAULT 'submitted' AFTER report_data";
    if(!isset($columns['released_by']))$add[]='ADD COLUMN released_by INT NULL AFTER updated_by';
    if(!isset($columns['released_at']))$add[]='ADD COLUMN released_at DATETIME NULL AFTER released_by';
    if($add)$db->query('ALTER TABLE early_years_reports '.implode(', ',$add));
    $ready=true;
}
function earlyYearsSetReportStatus(mysqli $db,int $reportId,string $nextStatus,int $adminId): void {
    earlyYearsEnsureReleaseSchema($db);
    if($reportId<1||!in_array($nextStatus,['approved','recalled'],true))throw new RuntimeException('Choose a valid report action.');
    $stmt=$db->prepare('SELECT release_status FROM early_years_reports WHERE id=?');$stmt->bind_param('i',$reportId);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$row)throw new RuntimeException('Early Years report not found.');
    if($nextStatus==='approved'&&$row['release_status']!=='submitted')throw new RuntimeException('Only a submitted report can be released.');
    if($nextStatus==='recalled'&&!in_array($row['release_status'],['approved','submitted'],true))throw new RuntimeException('Only a submitted or released report can be recalled.');
    if($nextStatus==='approved')$stmt=$db->prepare("UPDATE early_years_reports SET release_status='approved',released_by=?,released_at=NOW() WHERE id=?");
    else $stmt=$db->prepare("UPDATE early_years_reports SET release_status='recalled',released_by=NULL,released_at=NULL WHERE id=?");
    if($nextStatus==='approved')$stmt->bind_param('ii',$adminId,$reportId);else $stmt->bind_param('i',$reportId);
    $stmt->execute();$changed=$stmt->affected_rows;$stmt->close();
    if($changed!==1)throw new RuntimeException('The report status changed. Refresh and try again.');
}
