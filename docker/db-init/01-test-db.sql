-- Base dédiée aux tests PHPUnit (vidée à chaque exécution).
CREATE DATABASE IF NOT EXISTS wordpress_test;
GRANT ALL PRIVILEGES ON wordpress_test.* TO 'wp'@'%';
FLUSH PRIVILEGES;
