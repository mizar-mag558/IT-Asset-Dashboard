<?php
http_response_code(410);
header('Content-Type: text/plain; charset=UTF-8');
echo "Google authentication has been removed from this project.\nUse the main sign-in page with email and password instead.";
