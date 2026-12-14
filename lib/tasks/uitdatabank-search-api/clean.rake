namespace = File.basename(File.expand_path('..', __FILE__))

namespace "#{namespace}" do
  desc 'Remove generated files.'
  task :clean do |task|
    FileUtils.cd(ROOT_DIR) {
      FileUtils.rm_r('pkg', :force => true)
      FileUtils.rm_r('log', :force => true)
      FileUtils.rm('config.yml', :force => true)
      FileUtils.rm_r('features.yml', :force => true)
    }
  end
end
