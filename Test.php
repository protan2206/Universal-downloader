<?php
// video_downloader.php - All-in-one optimized video downloader
// Supports YouTube, Facebook, Instagram, Twitter, TikTok, Vimeo and more

// Configuration
define('DOWNLOAD_DIR', __DIR__ . '/downloads/');
define('MAX_FILE_SIZE', 500 * 1024 * 1024); // 500MB per video
define('CACHE_DIR', __DIR__ . '/cache/');
define('CACHE_DURATION', 300); // 5 minutes

// Create necessary directories
foreach ([DOWNLOAD_DIR, CACHE_DIR] as $dir) {
    if (!file_exists($dir)) mkdir($dir, 0755, true);
}

// Clean old files
cleanOldFiles();

// Handle download requests
if (isset($_GET['download'])) {
    handleDirectDownload();
    exit;
}

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';
    
    if ($action === 'get_formats') {
        echo json_encode(getVideoFormats($_POST['url'] ?? '', $_POST['playlist'] ?? 'false'));
    } elseif ($action === 'download') {
        echo json_encode(downloadVideo(
            $_POST['url'] ?? '', 
            $_POST['format'] ?? 'best', 
            $_POST['title'] ?? 'video',
            $_POST['playlist'] ?? 'false'
        ));
    }
    exit;
}

function handleDirectDownload() {
    $file = basename($_GET['download']);
    $name = basename($_GET['name'] ?? $file);
    $filepath = DOWNLOAD_DIR . $file;
    
    if (!file_exists($filepath) || strpos(realpath($filepath), realpath(DOWNLOAD_DIR)) !== 0) {
        http_response_code(404);
        die('File not found');
    }
    
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $mimeTypes = [
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'ogg' => 'video/ogg',
        'avi' => 'video/x-msvideo', 'mov' => 'video/quicktime', 'mkv' => 'video/x-matroska',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'flac' => 'audio/flac',
        'm4a' => 'audio/mp4', 'zip' => 'application/zip'
    ];
    
    header('Content-Type: ' . ($mimeTypes[$ext] ?? 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($filepath));
    header('Cache-Control: no-cache');
    header('Accept-Ranges: bytes');
    
    if (ob_get_level()) ob_end_clean();
    
    $fp = fopen($filepath, 'rb');
    while (!feof($fp)) {
        echo fread($fp, 8192);
        flush();
    }
    fclose($fp);
    unlink($filepath);
}

function getCacheKey($url, $isPlaylist) {
    return CACHE_DIR . md5($url . $isPlaylist) . '.json';
}

function getVideoFormats($url, $isPlaylist) {
    if (empty($url)) return ['success' => false, 'message' => 'URL required'];
    
    // Check cache
    $cacheFile = getCacheKey($url, $isPlaylist);
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < CACHE_DURATION)) {
        return json_decode(file_get_contents($cacheFile), true);
    }
    
    if (!commandExists('yt-dlp')) {
        return ['success' => false, 'message' => 'yt-dlp not installed'];
    }
    
    $playlistFlag = ($isPlaylist === 'true') ? '' : '--no-playlist';
    $cmd = sprintf(
        'yt-dlp --dump-json --no-warnings --skip-download %s %s 2>&1',
        $playlistFlag,
        escapeshellarg($url)
    );
    
    exec($cmd, $output, $code);
    if ($code !== 0) return ['success' => false, 'message' => 'Failed to fetch info'];
    
    $jsonLines = array_filter($output, fn($line) => !empty(trim($line)) && $line[0] === '{');
    if (empty($jsonLines)) return ['success' => false, 'message' => 'Invalid response'];
    
    $json = json_decode($jsonLines[0], true);
    if (!$json) return ['success' => false, 'message' => 'Parse error'];
    
    // Build format list
    $formats = [
        ['id' => 'best', 'label' => 'Best Quality (Video + Audio)', 'ext' => 'mp4'],
        ['id' => 'bestaudio', 'label' => 'Audio Only (MP3)', 'ext' => 'mp3']
    ];
    
    if (isset($json['formats'])) {
        $videoFormats = [];
        foreach ($json['formats'] as $fmt) {
            if (isset($fmt['height']) && $fmt['height'] > 0) {
                $quality = $fmt['height'] . 'p';
                if (!isset($videoFormats[$quality])) {
                    $videoFormats[$quality] = [
                        'id' => $fmt['format_id'],
                        'label' => $quality . ' - ' . strtoupper($fmt['ext'] ?? 'mp4'),
                        'ext' => $fmt['ext'] ?? 'mp4',
                        'height' => $fmt['height']
                    ];
                }
            }
        }
        usort($videoFormats, fn($a, $b) => $b['height'] - $a['height']);
        foreach ($videoFormats as $fmt) {
            unset($fmt['height']);
            $formats[] = $fmt;
        }
    }
    
    $videoCount = count($jsonLines);
    $isActualPlaylist = $videoCount > 1;
    $title = $json['title'] ?? 'Unknown';
    
    if ($isActualPlaylist) {
        $playlistTitle = $json['playlist_title'] ?? $json['playlist'] ?? 'Playlist';
        $title = "$playlistTitle ($videoCount videos)";
    }
    
    $result = [
        'success' => true,
        'title' => $title,
        'thumbnail' => $json['thumbnail'] ?? '',
        'duration' => $json['duration'] ?? 0,
        'formats' => $formats,
        'is_playlist' => $isActualPlaylist,
        'video_count' => $videoCount
    ];
    
    // Cache result
    file_put_contents($cacheFile, json_encode($result));
    
    return $result;
}

function downloadVideo($url, $formatId, $title, $isPlaylist) {
    if (empty($url)) return ['success' => false, 'message' => 'URL required'];
    
    $safeTitle = preg_replace('/[^a-zA-Z0-9\s\-_]/', '', $title);
    $safeTitle = substr(preg_replace('/\s+/', '_', $safeTitle), 0, 200) ?: 'video';
    $uniqueId = uniqid();
    
    if ($isPlaylist === 'true') {
        $folder = DOWNLOAD_DIR . $uniqueId . '_' . $safeTitle . '/';
        mkdir($folder, 0755, true);
        $outputTemplate = $folder . '%(title)s.%(ext)s';
    } else {
        $outputTemplate = DOWNLOAD_DIR . $uniqueId . '_' . $safeTitle . '.%(ext)s';
    }
    
    $cmd = 'yt-dlp --no-warnings ';
    
    if ($formatId === 'bestaudio') {
        $cmd .= '--extract-audio --audio-format mp3 --audio-quality 0 ';
    } elseif ($formatId === 'best') {
        $cmd .= '-f "bestvideo[ext=mp4]+bestaudio[ext=m4a]/best[ext=mp4]/best" --merge-output-format mp4 ';
    } else {
        $cmd .= '-f ' . escapeshellarg($formatId) . ' ';
    }
    
    $playlistFlag = ($isPlaylist === 'true') ? '--yes-playlist' : '--no-playlist';
    $cmd .= sprintf(
        '%s -o %s --max-filesize %dM %s 2>&1',
        $playlistFlag,
        escapeshellarg($outputTemplate),
        MAX_FILE_SIZE / (1024 * 1024),
        escapeshellarg($url)
    );
    
    exec($cmd, $output, $code);
    if ($code !== 0) {
        return ['success' => false, 'message' => 'Download failed: ' . implode(' ', array_slice($output, -3))];
    }
    
    // Handle playlist
    if ($isPlaylist === 'true' && isset($folder)) {
        $zipFile = $uniqueId . '_' . $safeTitle . '.zip';
        $zipPath = DOWNLOAD_DIR . $zipFile;
        
        if (!createZip($folder, $zipPath)) {
            return ['success' => false, 'message' => 'ZIP creation failed'];
        }
        
        deleteDirectory($folder);
        
        return [
            'success' => true,
            'filename' => $zipFile,
            'display_filename' => $safeTitle . '.zip',
            'filesize' => formatBytes(filesize($zipPath)),
            'download_url' => '?download=' . urlencode($zipFile) . '&name=' . urlencode($safeTitle . '.zip'),
            'is_playlist' => true
        ];
    }
    
    // Handle single video
    $files = glob(DOWNLOAD_DIR . $uniqueId . '_' . $safeTitle . '.*');
    if (empty($files)) return ['success' => false, 'message' => 'File not found'];
    
    $file = basename($files[0]);
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    $displayName = $safeTitle . '.' . $ext;
    
    return [
        'success' => true,
        'filename' => $file,
        'display_filename' => $displayName,
        'filesize' => formatBytes(filesize($files[0])),
        'download_url' => '?download=' . urlencode($file) . '&name=' . urlencode($displayName),
        'is_playlist' => false
    ];
}

function createZip($source, $destination) {
    if (!extension_loaded('zip')) return false;
    $zip = new ZipArchive();
    if (!$zip->open($destination, ZIPARCHIVE::CREATE)) return false;
    
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    
    foreach ($files as $file) {
        if (!$file->isDir()) {
            $filePath = $file->getRealPath();
            $relativePath = substr($filePath, strlen($source) + 1);
            $zip->addFile($filePath, $relativePath);
        }
    }
    
    return $zip->close();
}

function deleteDirectory($dir) {
    if (!file_exists($dir)) return true;
    if (!is_dir($dir)) return unlink($dir);
    
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') continue;
        if (!deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) return false;
    }
    return rmdir($dir);
}

function commandExists($cmd) {
    return !empty(shell_exec(sprintf('which %s 2>/dev/null', escapeshellarg($cmd))));
}

function formatBytes($bytes) {
    $units = ['bytes', 'KB', 'MB', 'GB'];
    $i = 0;
    while ($bytes >= 1024 && $i < 3) {
        $bytes /= 1024;
        $i++;
    }
    return number_format($bytes, 2) . ' ' . $units[$i];
}

function cleanOldFiles() {
    foreach ([DOWNLOAD_DIR, CACHE_DIR] as $dir) {
        $files = glob($dir . '*');
        $now = time();
        foreach ($files as $file) {
            if (is_file($file) && ($now - filemtime($file) >= 3600)) {
                unlink($file);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Universal Video Downloader</title>
    <style>
        *{margin:0;padding:0;box-sizing:border-box}
        body{font-family:'Segoe UI',sans-serif;background:linear-gradient(135deg,#667eea 0%,#764ba2 100%);min-height:100vh;padding:20px}
        .container{max-width:800px;margin:0 auto;background:#fff;border-radius:20px;padding:40px;box-shadow:0 20px 60px rgba(0,0,0,.3)}
        h1{color:#333;text-align:center;margin-bottom:10px;font-size:32px}
        .subtitle{text-align:center;color:#666;margin-bottom:30px;font-size:14px}
        .supported-sites{display:flex;justify-content:center;gap:15px;margin-bottom:30px;flex-wrap:wrap}
        .site-badge{background:#f0f0f0;padding:8px 16px;border-radius:20px;font-size:14px;color:#555}
        .input-group{margin-bottom:20px}
        label{display:block;margin-bottom:8px;color:#555;font-weight:600;font-size:14px}
        input[type="text"]{width:100%;padding:15px;border:2px solid #e0e0e0;border-radius:10px;font-size:16px;transition:all .3s}
        input[type="text"]:focus{outline:none;border-color:#667eea;box-shadow:0 0 0 3px rgba(102,126,234,.1)}
        .checkbox-group{display:flex;align-items:center;gap:10px;margin-bottom:20px;padding:15px;background:#f7fafc;border-radius:10px;cursor:pointer;transition:all .3s}
        .checkbox-group:hover{background:#edf2f7}
        .checkbox-group input[type="checkbox"]{width:20px;height:20px;cursor:pointer;accent-color:#667eea}
        .checkbox-group label{margin:0;cursor:pointer;font-weight:500;flex:1;font-size:14px}
        .playlist-badge{display:inline-block;background:#667eea;color:#fff;padding:4px 12px;border-radius:12px;font-size:12px;font-weight:600}
        select{width:100%;padding:15px;border:2px solid #e0e0e0;border-radius:10px;font-size:16px;background:#fff;cursor:pointer;transition:all .3s}
        select:focus{outline:none;border-color:#667eea;box-shadow:0 0 0 3px rgba(102,126,234,.1)}
        button{width:100%;padding:15px;border:none;border-radius:10px;font-size:16px;font-weight:600;cursor:pointer;transition:all .3s;margin-bottom:10px}
        .btn-fetch{background:#667eea;color:#fff}
        .btn-fetch:hover{background:#5568d3;transform:translateY(-2px);box-shadow:0 5px 15px rgba(102,126,234,.4)}
        .btn-download{background:#48bb78;color:#fff}
        .btn-download:hover{background:#38a169;transform:translateY(-2px);box-shadow:0 5px 15px rgba(72,187,120,.4)}
        .btn-download:disabled{background:#cbd5e0;cursor:not-allowed;transform:none}
        .video-info{display:none;background:#f7fafc;padding:20px;border-radius:10px;margin:20px 0}
        .video-info.show{display:block;animation:fadeIn .5s}
        @keyframes fadeIn{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:translateY(0)}}
        .video-info img{width:100%;border-radius:10px;margin-bottom:15px;max-height:300px;object-fit:cover}
        .video-title{font-size:18px;font-weight:600;color:#333;margin-bottom:10px}
        .video-duration{color:#666;font-size:14px}
        .message{padding:15px;border-radius:10px;margin-bottom:20px;display:none;font-size:14px}
        .message.show{display:block;animation:slideIn .3s}
        @keyframes slideIn{from{opacity:0;transform:translateX(-10px)}to{opacity:1;transform:translateX(0)}}
        .message.error{background:#fed7d7;color:#c53030;border-left:4px solid #c53030}
        .message.success{background:#c6f6d5;color:#2f855a;border-left:4px solid #2f855a}
        .message.info{background:#bee3f8;color:#2c5282;border-left:4px solid #2c5282}
        .message.warning{background:#feebc8;color:#c05621;border-left:4px solid #c05621}
        .loader{display:none;text-align:center;padding:20px}
        .loader.show{display:block}
        .spinner{border:4px solid #f3f3f3;border-top:4px solid #667eea;border-radius:50%;width:40px;height:40px;animation:spin 1s linear infinite;margin:0 auto}
        @keyframes spin{0%{transform:rotate(0deg)}100%{transform:rotate(360deg)}}
        .info-box{background:#fff5f5;padding:20px;border-radius:10px;margin-top:30px;border-left:4px solid #fc8181}
        .info-box h3{color:#c53030;margin-bottom:10px;font-size:16px}
        .info-box p{color:#666;line-height:1.6;font-size:13px}
        .playlist-info{background:#e6fffa;padding:15px;border-radius:10px;margin-bottom:15px;border-left:4px solid #38b2ac;display:none}
        .playlist-info h4{color:#234e52;margin-bottom:5px;font-size:14px}
        .playlist-info p{color:#2c7a7b;font-size:13px}
    </style>
</head>
<body>
    <div class="container">
        <h1>🎬 Universal Video Downloader</h1>
        <p class="subtitle">Fast downloads from YouTube, Facebook, Instagram, Twitter & more</p>
        <div class="supported-sites">
            <span class="site-badge">YouTube</span>
            <span class="site-badge">Facebook</span>
            <span class="site-badge">Instagram</span>
            <span class="site-badge">Twitter</span>
            <span class="site-badge">TikTok</span>
            <span class="site-badge">Vimeo</span>
        </div>
        <div id="message" class="message"></div>
        <div class="input-group">
            <label for="videoUrl">Video URL or Playlist URL</label>
            <input type="text" id="videoUrl" placeholder="Paste video or playlist URL here...">
        </div>
        <div class="checkbox-group" onclick="document.getElementById('playlistCheck').click()">
            <input type="checkbox" id="playlistCheck">
            <label for="playlistCheck">Download Full Playlist</label>
            <span class="playlist-badge">NEW</span>
        </div>
        <button class="btn-fetch" onclick="fetchFormats()">Get Video Info</button>
        <div class="loader" id="loader">
            <div class="spinner"></div>
            <p style="margin-top:10px;color:#666">Processing...</p>
        </div>
        <div class="video-info" id="videoInfo">
            <div id="playlistInfoBox" class="playlist-info">
                <h4>📁 Playlist Detected</h4>
                <p id="playlistDetails"></p>
            </div>
            <img id="videoThumbnail" src="" alt="Video thumbnail">
            <div class="video-title" id="videoTitle"></div>
            <div class="video-duration" id="videoDuration"></div>
        </div>
        <div class="input-group" id="formatGroup" style="display:none">
            <label for="formatSelect">Select Format</label>
            <select id="formatSelect"></select>
        </div>
        <button class="btn-download" id="downloadBtn" onclick="startDownload()" disabled>Download Video</button>
        <div class="info-box">
            <h3>⚠️ Requirements</h3>
            <p>Requires <strong>yt-dlp</strong> installed on server. Install: <code>pip install yt-dlp</code><br>Server needs shell_exec enabled and write permissions for downloads directory.<br><strong>Playlist:</strong> All videos packaged as ZIP file.</p>
        </div>
    </div>
    <script>
        let currentFormats=[],currentVideoTitle='',isPlaylistDownload=!1;
        function showMessage(t,e){const s=document.getElementById('message');s.textContent=t,s.className=`message ${e} show`,setTimeout(()=>s.classList.remove('show'),5e3)}
        function showLoader(t){document.getElementById('loader').classList.toggle('show',t)}
        function formatDuration(t){const e=Math.floor(t/3600),s=Math.floor(t%3600/60),o=t%60;return e>0?`${e}:${s.toString().padStart(2,'0')}:${o.toString().padStart(2,'0')}`:`${s}:${o.toString().padStart(2,'0')}`}
        async function fetchFormats(){const t=document.getElementById('videoUrl').value.trim(),e=document.getElementById('playlistCheck').checked;if(!t)return void showMessage('Please enter a video URL','error');showLoader(!0),document.getElementById('videoInfo').classList.remove('show'),document.getElementById('formatGroup').style.display='none',document.getElementById('downloadBtn').disabled=!0,document.getElementById('playlistInfoBox').style.display='none';try{const s=new FormData;s.append('action','get_formats'),s.append('url',t),s.append('playlist',e?'true':'false');const o=await fetch('',{method:'POST',body:s}),n=await o.json();if(n.success){if(currentFormats=n.formats,currentVideoTitle=n.title,isPlaylistDownload=e&&n.is_playlist,n.is_playlist&&(document.getElementById('playlistInfoBox').style.display='block',document.getElementById('playlistDetails').textContent=`This playlist contains ${n.video_count} videos. They will be downloaded as a ZIP file.`,e||showMessage('Playlist detected! Check "Download Full Playlist" to download all videos.','warning')),n.thumbnail&&(document.getElementById('videoThumbnail').src=n.thumbnail),document.getElementById('videoTitle').textContent=n.title,n.is_playlist?document.getElementById('videoDuration').textContent='':document.getElementById('videoDuration').textContent=`Duration: ${formatDuration(n.duration)}`,document.getElementById('videoInfo').classList.add('show'),document.getElementById('formatSelect').innerHTML='',n.formats.forEach(t=>{const e=document.createElement('option');e.value=t.id,e.textContent=t.label,document.getElementById('formatSelect').appendChild(e)}),document.getElementById('formatGroup').style.display='block',document.getElementById('downloadBtn').disabled=!1,isPlaylistDownload)document.getElementById('downloadBtn').textContent=`Download Playlist (${n.video_count} videos)`;else document.getElementById('downloadBtn').textContent='Download Video';showMessage('Video information loaded successfully!','success')}else showMessage(n.message||'Failed to fetch video information','error')}catch(t){showMessage('Error: '+t.message,'error')}finally{showLoader(!1)}}
        async function startDownload(){const t=document.getElementById('videoUrl').value.trim(),e=document.getElementById('formatSelect').value,s=document.getElementById('playlistCheck').checked;showLoader(!0),isPlaylistDownload?showMessage('Starting playlist download... This may take several minutes','info'):showMessage('Starting download... This may take a few moments','info');try{const o=new FormData;o.append('action','download'),o.append('url',t),o.append('format',e),o.append('title',currentVideoTitle),o.append('playlist',s?'true':'false');const n=await fetch('',{method:'POST',body:o}),a=await n.json();a.success?(a.is_playlist?showMessage(`Playlist ready! ZIP: ${a.display_filename} (${a.filesize})`,'success'):showMessage(`Download ready! File: ${a.display_filename} (${a.filesize})`,'success'),window.location.href=a.download_url):showMessage(a.message||'Download failed','error')}catch(t){showMessage('Error: '+t.message,'error')}finally{showLoader(!1)}}
        document.getElementById('videoUrl').addEventListener('keypress',t=>{'Enter'===t.key&&fetchFormats()});
        document.getElementById('playlistCheck').addEventListener('click',t=>t.stopPropagation());
    </script>
</body>
</html>
