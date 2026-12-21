CREATE DATABASE IF NOT EXISTS delivery_new;
CREATE DATABASE IF NOT EXISTS delivery_old;
CREATE DATABASE IF NOT EXISTS delivery_fluent;
GRANT ALL PRIVILEGES ON delivery_new.* TO 'delivery'@'%';
GRANT ALL PRIVILEGES ON delivery_old.* TO 'delivery'@'%';
GRANT ALL PRIVILEGES ON delivery_fluent.* TO 'delivery'@'%';
FLUSH PRIVILEGES;
